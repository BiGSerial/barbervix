<?php

namespace App\Mail\Transport;

use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Recusa definitiva do envio: a KingHost respondeu 4xx ou a mensagem usa algo que a API não aceita
 * (cópia, cópia oculta, anexo). Tentar de novo não resolve e pode duplicar o e-mail, então a fila
 * marca o envio como falho na primeira vez (ver TransactionalMail::middleware()).
 */
final class KingHostPermanentFailure extends TransportException {}
