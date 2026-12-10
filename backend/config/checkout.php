<?php

return [
    // Simulador de cobrança externa (1.33a). Só para desenvolvimento/demonstração: recusado em produção
    // mesmo se ligado. Não fala com nenhuma operadora e não move dinheiro.
    'simulator' => (bool) env('CHECKOUT_SIMULATOR', false),
    // Validade de uma tentativa pendente.
    'attempt_minutes' => 10,
    // Fila da maquininha: tempo para o cliente chegar ao terminal reservado.
    'terminal_reservation_seconds' => 120,
    // Link do autoatendimento.
    'link_minutes' => 15,

    // Chave própria (base64, 32 bytes) que cifra os tokens OAuth da operadora. Nunca a APP_KEY.
    'token_key' => env('CHECKOUT_TOKEN_KEY'),

    // Mercado Pago (1.33b–e): conta do ESTABELECIMENTO via OAuth. Sem split, sem marketplace_fee,
    // sem carteira, sem transferência, sem reembolso por API. Tudo desligado por padrão.
    'mercadopago' => [
        'enabled' => (bool) env('MERCADOPAGO_ENABLED', false),
        // sandbox (credenciais de teste) ou production; production exige a segunda chave.
        'environment' => env('MERCADOPAGO_ENVIRONMENT', 'sandbox'),
        'production_enabled' => (bool) env('MERCADOPAGO_PRODUCTION_ENABLED', false),
        'channels' => [
            'point' => (bool) env('MERCADOPAGO_POINT_ENABLED', false),
            'qr' => (bool) env('MERCADOPAGO_QR_ENABLED', false),
            'pix' => (bool) env('MERCADOPAGO_PIX_ENABLED', false),
        ],
        'client_id' => env('MERCADOPAGO_CLIENT_ID'),
        'client_secret' => env('MERCADOPAGO_CLIENT_SECRET'),
        'redirect_uri' => env('MERCADOPAGO_REDIRECT_URI'),
        // "assinatura secreta" das notificações (Webhooks > Configurar notificações)
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        'pkce' => (bool) env('MERCADOPAGO_PKCE', true),
        // Endereços oficiais (developers.mercadopago.com, consulta em 10/12/2026)
        'api_url' => 'https://api.mercadopago.com',
        'auth_url' => 'https://auth.mercadopago.com/authorization',
        'allowed_hosts' => ['api.mercadopago.com', 'auth.mercadopago.com'],
        'connect_timeout' => 5,
        'timeout' => 15,
    ],
];
