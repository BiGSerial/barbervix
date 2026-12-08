<?php

namespace App\Actions\Commission;

use App\Audit\AuditLogger;
use App\Domain\Commission\PayoutDocument;
use App\Domain\Commission\SignatureImage;
use App\Exceptions\BusinessRuleException;
use App\Models\CommissionPayout;
use App\Models\User;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/** Assinatura e contestação do recibo pelo profissional (1.14, R9–R12). Quem é o dono é checado no controller. */
final class SignPayout
{
    public const MAX_PASSWORD_TRIES = 5;

    public const DECAY_SECONDS = 900;

    public function __construct(private readonly AuditLogger $audit) {}

    public function sign(CommissionPayout $payout, User $user, string $password, string $signature, string $ip, ?string $userAgent): CommissionPayout
    {
        $key = 'receipt-sign:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, self::MAX_PASSWORD_TRIES)) {
            throw new BusinessRuleException('too_many_attempts', 'Muitas tentativas de senha. Tente de novo em '.(int) ceil(RateLimiter::availableIn($key) / 60).' min.', 429);
        }
        if (! Hash::check($password, (string) $user->getAuthPassword())) {
            RateLimiter::hit($key, self::DECAY_SECONDS);
            throw new BusinessRuleException('invalid_password', 'Senha incorreta.', 422, ['password' => ['Senha incorreta.']]);
        }
        RateLimiter::clear($key);
        $image = SignatureImage::clean($signature);

        return DB::transaction(function () use ($payout, $user, $image, $ip, $userAgent) {
            $locked = CommissionPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);
            if (! PayoutDocument::intact($locked)) {
                throw new BusinessRuleException('document_mismatch', 'O conteúdo do recibo não confere. Avise a gerência.', 409);
            }
            $signedAt = CarbonImmutable::now();
            $imageHash = hash('sha256', (string) base64_decode($image, true));
            $locked->forceFill([
                'status' => CommissionPayout::SIGNED, 'signed_at' => $signedAt, 'signed_by' => $user->id, 'signer_name' => $user->name,
                'signer_ip' => mb_substr($ip, 0, 45), 'signer_user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 255),
                'signature_image' => $image, 'signature_image_hash' => $imageHash,
                'evidence_hash' => hash('sha256', implode('|', [$locked->document_hash, $signedAt->utc()->format('Y-m-d\TH:i:s.u\Z'), $user->id, $imageHash])),
            ])->save();
            // Sem IP, navegador ou imagem na auditoria (R7 da 1.14).
            $this->audit->record('commission_payout.signed', $locked, ['status' => CommissionPayout::statusLabel(CommissionPayout::PENDING)], [
                'status' => CommissionPayout::statusLabel(CommissionPayout::SIGNED), 'number' => $locked->code(), 'net' => Money::format($locked->net_cents),
            ], $locked->unit_id, null, $user->id);

            return $locked;
        });
    }

    public function dispute(CommissionPayout $payout, User $user, string $reason): CommissionPayout
    {
        return DB::transaction(function () use ($payout, $user, $reason) {
            $locked = CommissionPayout::query()->whereKey($payout->id)->lockForUpdate()->firstOrFail();
            $this->assertPending($locked);
            $locked->forceFill(['status' => CommissionPayout::DISPUTED, 'disputed_at' => now(), 'dispute_reason' => $reason])->save();
            $this->audit->record('commission_payout.disputed', $locked, ['status' => CommissionPayout::statusLabel(CommissionPayout::PENDING)], [
                'status' => CommissionPayout::statusLabel(CommissionPayout::DISPUTED), 'number' => $locked->code(), 'reason' => $reason,
            ], $locked->unit_id, null, $user->id);

            return $locked;
        });
    }

    private function assertPending(CommissionPayout $payout): void
    {
        if ($payout->status !== CommissionPayout::PENDING) {
            throw new BusinessRuleException('invalid_status', 'Este recibo está '.mb_strtolower(CommissionPayout::statusLabel($payout->status)).'.', 409);
        }
    }
}
