<?php

namespace App\Actions\Members;

use App\Audit\AuditLogger;
use App\Exceptions\BusinessRuleException;
use App\Mail\MailBrand;
use App\Mail\MemberInvitationMail;
use App\Models\MemberInvitation;
use App\Models\Membership;
use App\Models\User;
use App\Support\Links;
use App\Support\Security\BlindIndex;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Convida, reenvia e cancela convites de equipe (docs/etapa-1/1.1c-convite-de-equipe.md).
 *
 * A resposta é a mesma tendo ou não conta no BarberVix (C2): nada aqui revela
 * se o e-mail existe em outra barbearia.
 */
final class InviteMember
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly GrantCheck $grants,
        private readonly BlindIndex $blindIndex,
    ) {}

    /**
     * @param  array{name: string, email: string, role_id: string, all_units: bool, unit_ids: list<string>}  $data
     */
    public function create(array $data): MemberInvitation
    {
        $actor = $this->context->membership();
        $role = $this->grants->findRole($data['role_id']);
        $unitIds = $this->grants->authorize($actor, $role, $data['all_units'], $data['unit_ids']);
        $emailHash = $this->blindIndex->email($data['email']);
        $token = self::newToken();

        $invitation = DB::transaction(function () use ($data, $role, $unitIds, $emailHash, $token) {
            // C3: só fala da própria barbearia (consultas filtradas pela organização do contexto).
            $user = User::query()->where('email_hash', $emailHash)->first();
            if ($user && Membership::query()->where('user_id', $user->id)->exists()) {
                throw new BusinessRuleException('member_exists', 'Esta pessoa já faz parte da equipe.', 409);
            }

            $pending = MemberInvitation::query()
                ->where('email_hash', $emailHash)->where('status', MemberInvitation::PENDING)
                ->lockForUpdate()->first();
            if ($pending) {
                if ($pending->isOpen()) {
                    throw new BusinessRuleException('invite_pending', 'Já existe um convite pendente para este e-mail. Use "Reenviar".', 409);
                }
                $this->close($pending, MemberInvitation::EXPIRED); // C4
            }

            $invitation = MemberInvitation::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'role_id' => $role->id,
                'all_units' => $data['all_units'],
                'token_hash' => MemberInvitation::hashToken($token),
                'status' => MemberInvitation::PENDING,
                'expires_at' => now()->addDays(MemberInvitation::VALID_DAYS),
                'invited_by' => $this->context->membership()->user_id,
            ]);
            $invitation->units()->sync($unitIds);

            $this->audit->record('member.invited', $invitation, null, [
                'role' => $role->key,
                'all_units' => $invitation->all_units,
                'unit_ids' => $unitIds,
            ]);

            return $invitation;
        });

        $invitation->load(['role', 'units']);
        $this->send($invitation, $token);

        return $invitation;
    }

    public function resend(MemberInvitation $invitation): MemberInvitation
    {
        $this->assertCanManage($invitation);
        $token = self::newToken();

        $invitation = DB::transaction(function () use ($invitation, $token) {
            $invitation = MemberInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (! in_array($invitation->effectiveStatus(), [MemberInvitation::PENDING, MemberInvitation::EXPIRED], true)) {
                throw new BusinessRuleException('invite_closed', 'Este convite já foi encerrado.', 409);
            }
            if ($invitation->status === MemberInvitation::EXPIRED) {
                // Reabrir um vencido não pode furar a regra de um pendente por e-mail.
                $other = MemberInvitation::query()->where('email_hash', $invitation->email_hash)
                    ->where('status', MemberInvitation::PENDING)->where('id', '!=', $invitation->id)->exists();
                if ($other) {
                    throw new BusinessRuleException('invite_pending', 'Já existe um convite pendente para este e-mail.', 409);
                }
            }

            // Novo código: o link anterior deixa de valer.
            $invitation->forceFill([
                'token_hash' => MemberInvitation::hashToken($token),
                'status' => MemberInvitation::PENDING,
                'expires_at' => now()->addDays(MemberInvitation::VALID_DAYS),
                'closed_at' => null,
            ])->save();

            $this->audit->record('member.invite_resent', $invitation);

            return $invitation;
        });

        $invitation->load(['role', 'units']);
        $this->send($invitation, $token);

        return $invitation;
    }

    public function revoke(MemberInvitation $invitation): MemberInvitation
    {
        $this->assertCanManage($invitation);

        return DB::transaction(function () use ($invitation) {
            $invitation = MemberInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            if (! $invitation->isOpen()) {
                throw new BusinessRuleException('invite_closed', 'Só um convite pendente pode ser cancelado.', 409);
            }
            $this->close($invitation, MemberInvitation::REVOKED);
            $this->audit->record('member.invite_revoked', $invitation);

            return $invitation->load(['role', 'units']);
        });
    }

    /**
     * Ações que a pessoa logada pode fazer com o convite (C7).
     *
     * @return list<string>
     */
    public function allowedActions(MemberInvitation $invitation): array
    {
        if (! $this->canManage($invitation)) {
            return [];
        }

        return match ($invitation->effectiveStatus()) {
            MemberInvitation::PENDING => ['resend', 'revoke'],
            MemberInvitation::EXPIRED => ['resend'],
            default => [],
        };
    }

    public static function link(string $token): string
    {
        return Links::site(app(TenantContext::class)->organization(), '/convite/'.$token); // H5: no endereço da barbearia
    }

    private function close(MemberInvitation $invitation, string $status): void
    {
        $invitation->forceFill(['status' => $status, 'closed_at' => now()])->save();
    }

    private function canManage(MemberInvitation $invitation): bool
    {
        $actor = $this->context->membership();
        if (! $invitation->role->isSubsetOf($actor->role)) {
            return false;
        }
        if ($invitation->all_units) {
            return $actor->all_units;
        }

        return $invitation->units->every(fn ($unit) => $actor->canAccessUnit($unit));
    }

    private function assertCanManage(MemberInvitation $invitation): void
    {
        if (! $this->canManage($invitation)) {
            throw new BusinessRuleException('insufficient_role', 'Você não pode mexer neste convite.', 403);
        }
    }

    private static function newToken(): string
    {
        return Str::random(48);
    }

    /** C5: envia depois de gravar; se falhar, o convite continua e pode ser reenviado. */
    private function send(MemberInvitation $invitation, string $token): void
    {
        try {
            Mail::to($invitation->email)->send(new MemberInvitationMail(
                organizationName: $this->context->organization()->publicName(),
                roleName: $invitation->role->name,
                inviteeName: $invitation->name,
                link: self::link($token),
                expiresAt: $invitation->expires_at,
                brand: MailBrand::forOrganization($this->context->organization()),
            ));
        } catch (Throwable $e) {
            // Sem o e-mail nem a mensagem da exceção no log (podem conter o endereço).
            Log::warning('Falha ao enviar convite de equipe.', ['invitation_id' => $invitation->id, 'exception' => $e::class]);
        }
    }
}
