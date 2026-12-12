<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Monitoring\MailTracker;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 1.40 (M3): aviso de devolução (bounce) da KingHost, em application/x-www-form-urlencoded com
 * bounce_code, bounce_description, sender, to, subject e x-smtplw (o id que mandamos no envio).
 * A KingHost não assina o aviso: o segredo vai no próprio endereço. O destinatário, o remetente e o
 * assunto que vêm no aviso são ignorados: nada disso é gravado.
 */
final class KingHostWebhookController extends Controller
{
    public function __invoke(Request $request, string $token): Response
    {
        $expected = (string) config('monitoring.kinghost_webhook_token');
        if ($expected === '' || ! hash_equals($expected, $token)) {
            abort(404);
        }
        $id = (string) $request->input('x-smtplw', '');
        if (preg_match('/^[0-9a-f-]{36}$/', $id)) {
            MailTracker::bounced($id, (string) $request->input('bounce_code', ''), (string) $request->input('bounce_description', ''));
        }

        // Sempre 200 vazio: id desconhecido não faz a KingHost repetir nem revela o que existe.
        return response()->noContent(200);
    }
}
