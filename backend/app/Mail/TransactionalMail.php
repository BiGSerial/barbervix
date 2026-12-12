<?php

namespace App\Mail;

use App\Domain\Monitoring\MailTracker;
use App\Mail\Transport\FailOnPermanentMailFailure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\Factory as Queue;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Support\Str;

/**
 * Base dos e-mails transacionais (1.37): vão pela fila depois do commit, com o conteúdo cifrado na
 * fila (o endereço e o link não ficam legíveis no Redis nem em failed_jobs). Mesmo visual para todos,
 * com a marca de quem envia. Cada e-mail diz o título, o texto, o botão e o rodapé.
 */
abstract class TransactionalMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** Tentativas do envio pelo provedor (o servidor de e-mail pode recusar por um instante). */
    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public MailBrand $brand;

    /** 1.40: identifica o e-mail na medição e no aviso de devolução da KingHost (x-smtplw). */
    public string $trackingId;

    public const TRACKING_HEADER = 'X-BarberVix-Mail-Id';

    public function __construct(?MailBrand $brand = null)
    {
        $this->brand = $brand ?? MailBrand::platform();
        $this->trackingId = (string) Str::uuid7();
        $this->afterCommit();
    }

    /** 1.40 (M1): o pedido de envio é registrado quando o e-mail entra na fila. */
    public function queue(Queue $queue)
    {
        MailTracker::requested($this->trackingId, $this->brand->organizationId, class_basename($this));

        return parent::queue($queue);
    }

    /** 1.40 (M4): a fila desistiu deste e-mail. */
    public function failed(\Throwable $e): void
    {
        MailTracker::failed($this->trackingId, $e);
    }

    public function headers(): Headers
    {
        return new Headers(text: [self::TRACKING_HEADER => $this->trackingId]);
    }

    /**
     * Recusa definitiva do provedor (4xx, mensagem que ele não aceita) falha na hora, sem nova
     * tentativa: reenviar não resolve e pode duplicar o e-mail. Tempo esgotado e 5xx seguem $tries.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new FailOnPermanentMailFailure];
    }

    abstract protected function subjectLine(): string;

    /**
     * Blocos do corpo: título, parágrafos, botão e observação.
     *
     * @return array{title: string, paragraphs: list<string>, action?: array{label: string, url: string}|null, note?: string}
     */
    abstract protected function body(): array;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        $body = $this->body();

        return new Content(
            view: 'mail.layout',
            text: 'mail.layout-text',
            with: [
                'brand' => $this->brand,
                'title' => $body['title'],
                'paragraphs' => $body['paragraphs'],
                'action' => $body['action'] ?? null,
                'note' => $body['note'] ?? null,
                // Provedor sem imagem embutida (KingHost): o cabeçalho mostra o nome da marca.
                'logo' => config('mail.mailers.'.config('mail.default').'.inline_images', true) ? $this->brand->logoBytes() : null,
            ],
        );
    }
}
