<?php

return [
    // 1.40 (M7): e-mails acompanhados ficam este tempo e depois são apagados.
    'mail_retention_days' => (int) env('MONITORING_MAIL_RETENTION_DAYS', 90),
    // 1.40 (M3): aviso de devolução da KingHost. Sem token, o endereço responde 404.
    // O token vai no endereço cadastrado no painel da KingHost; nunca em log.
    'kinghost_webhook_token' => env('KINGHOST_WEBHOOK_TOKEN'),
    // 1.40 (M9): serviço parado se o último sinal for mais antigo que isto.
    'heartbeat_stale_seconds' => 180,
];
