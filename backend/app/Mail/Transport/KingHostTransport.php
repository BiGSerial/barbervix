<?php

namespace App\Mail\Transport;

use App\Logging\RedactPersonalData;
use App\Mail\TransactionalMail;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\MessageConverter;

/**
 * Envio pela API "SMTP Transacional" da KingHost (POST {url}/messages), sem SMTP.
 *
 * - Sucesso só com HTTP 201.
 * - 4xx: KingHostPermanentFailure (a fila não tenta de novo, para não duplicar o e-mail).
 * - 5xx e tempo esgotado: TransportException comum (a fila tenta de novo, conforme TransactionalMail).
 * - Sem campo para cópia, cópia oculta ou anexo na API: recusados antes de chamar a KingHost.
 * - O token vai só no cabeçalho x-auth-token; nunca em mensagem de erro nem em log.
 */
final class KingHostTransport extends AbstractTransport
{
    private readonly string $token;

    private readonly string $url;

    private readonly int $timeout;

    /**
     * @param  array{token?: string|null, url?: string|null, timeout?: int|string|null}  $config
     */
    public function __construct(array $config)
    {
        parent::__construct();

        $this->token = (string) ($config['token'] ?? '');
        $this->url = rtrim((string) ($config['url'] ?? ''), '/');
        $this->timeout = (int) ($config['timeout'] ?? 15);
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->token === '' || $this->url === '') {
            throw new KingHostPermanentFailure('KingHost: KINGHOST_SMTP_TOKEN e KINGHOST_SMTP_URL precisam estar configurados.');
        }

        $original = $message->getOriginalMessage();
        if (! $original instanceof Message) {
            throw new KingHostPermanentFailure('KingHost: mensagem MIME bruta não é suportada por este envio.');
        }
        $email = MessageConverter::toEmail($original);

        if ($email->getCc() !== [] || $email->getBcc() !== []) {
            throw new KingHostPermanentFailure('KingHost: cópia (CC) e cópia oculta (BCC) não são suportadas por este envio.');
        }
        if ($email->getAttachments() !== []) {
            throw new KingHostPermanentFailure('KingHost: anexos (inclusive imagens embutidas) não são suportados por este envio.');
        }

        $from = $email->getFrom()[0] ?? $message->getEnvelope()->getSender();
        $to = array_map(fn (Address $address) => $address->getAddress(), $email->getTo());
        if ($to === []) {
            throw new KingHostPermanentFailure('KingHost: a mensagem não tem destinatário.');
        }

        $html = self::text($email->getHtmlBody());
        $isHtml = $html !== null;

        $payload = [
            'from' => $from->getAddress(),
            'to' => $to,
            'subject' => (string) $email->getSubject(),
            'body' => $isHtml ? $html : (string) self::text($email->getTextBody()),
            'headers' => ['Content-Type' => $isHtml ? 'text/html; charset=UTF-8' : 'text/plain; charset=UTF-8'],
        ];
        // 1.40 (M3): a KingHost devolve este valor no aviso de devolução, e assim achamos o e-mail.
        $tracking = $email->getHeaders()->get(TransactionalMail::TRACKING_HEADER)?->getBodyAsString();
        if (is_string($tracking) && preg_match('/^[0-9a-f-]{36}$/', $tracking)) {
            $payload['headers']['x-smtplw'] = $tracking;
        }

        try {
            $response = Http::withHeaders(['x-auth-token' => $this->token])
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                ->post($this->url.'/messages', $payload);
        } catch (ConnectionException) {
            // Sem detalhe da exceção: a mensagem original pode trazer a URL e cabeçalhos.
            throw new TransportException('KingHost: sem resposta da API (tempo esgotado ou conexão recusada).');
        }

        if ($response->status() !== 201) {
            $error = sprintf('KingHost: envio recusado (HTTP %d)%s', $response->status(), self::detail($response));

            throw $response->status() >= 400 && $response->status() < 500
                ? new KingHostPermanentFailure($error)
                : new TransportException($error);
        }

        $id = self::messageId($response);
        if ($id !== null) {
            $message->setMessageId($id);
        }
        // Só o id da KingHost: sem destinatário, assunto ou corpo (dados pessoais fora do log).
        Log::info('E-mail aceito pela KingHost.', ['kinghost_message_id' => $id]);
    }

    public function __toString(): string
    {
        return 'kinghost';
    }

    /** @param  resource|string|null  $body */
    private static function text(mixed $body): ?string
    {
        if (is_resource($body)) {
            $body = stream_get_contents($body);
        }

        return is_string($body) && $body !== '' ? $body : null;
    }

    /** errors[0].detail da resposta, sem e-mails nem números pessoais que a API possa ecoar. */
    private static function detail(Response $response): string
    {
        $detail = $response->json('errors.0.detail');

        return is_string($detail) && $detail !== ''
            ? ': '.RedactPersonalData::redactString(mb_substr($detail, 0, 300))
            : '';
    }

    private static function messageId(Response $response): ?string
    {
        foreach (['id', 'data.id', 'data.attributes.id'] as $key) {
            $value = $response->json($key);
            if (is_string($value) || is_int($value)) {
                return (string) $value;
            }
        }

        $location = $response->header('Location');

        return $location !== '' ? basename($location) : null;
    }
}
