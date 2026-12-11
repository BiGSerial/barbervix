<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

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

    public function __construct(?MailBrand $brand = null)
    {
        $this->brand = $brand ?? MailBrand::platform();
        $this->afterCommit();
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
                'logo' => $this->brand->logoBytes(),
            ],
        );
    }
}
