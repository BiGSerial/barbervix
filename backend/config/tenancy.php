<?php

/*
| Banco por barbearia (ADR-0008) e credenciais (ADR-0009).
*/
return [
    // false: tudo num banco só (desenvolvimento e testes atuais); true: cada barbearia no próprio banco.
    'databases' => (bool) env('TENANCY_DATABASES', false),

    // Conexão do banco central (contas, registro das barbearias, índices). Em requisições de uma
    // barbearia, a conexão padrão passa a ser a dela (`tenant`); o central segue por este nome.
    'central_connection' => env('DB_CONNECTION', 'pgsql'),

    // Domínio dos endereços das barbearias: <endereco>.<domain>.
    'domain' => env('TENANT_DOMAIN', 'vixforge.com.br'),

    // Endereço da empresa BarberVix (página dela e painel de clientes). Nunca abre painel de barbearia.
    'platform_host' => env('PLATFORM_HOST', 'barbervix.vixforge.com.br'),

    // true: o servidor decide pelo endereço o que cada um pode fazer (H1–H7, 1.37). Sem a variável,
    // fica ligado em produção e desligado no desenvolvimento (um endereço só, sem subdomínios).
    'hosts' => (bool) env('TENANCY_HOSTS', env('APP_ENV') === 'production'),

    // "Fale com a gente" da página do BarberVix (vazio: o botão não aparece).
    'contact_email' => env('PLATFORM_CONTACT_EMAIL'),

    // Chave própria para cifrar as senhas dos bancos (nunca a APP_KEY). base64:… de 32 bytes.
    'credentials_key' => env('TENANT_CREDENTIALS_KEY'),
    // Chave anterior, só durante a rotação (--rekey).
    'previous_credentials_key' => env('TENANT_CREDENTIALS_PREVIOUS_KEY'),

    // Usuário com CREATEDB e CREATEROLE, usado só no provisionamento e no encerramento.
    'admin' => [
        // Variável vazia no .env conta como ausente (o .env.example as traz em branco).
        'host' => env('TENANT_DB_HOST') ?: env('DB_HOST', '127.0.0.1'),
        'port' => env('TENANT_DB_PORT') ?: env('DB_PORT', '5432'),
        'username' => env('TENANT_ADMIN_USERNAME') ?: env('DB_USERNAME'),
        'password' => env('TENANT_ADMIN_PASSWORD') ?: env('DB_PASSWORD'),
        'database' => env('TENANT_ADMIN_DATABASE') ?: 'postgres',
    ],

    // Endereços que nenhuma barbearia pode usar.
    'reserved' => ['admin', 'api', 'app', 'www', 'demo', 'mail', 'smtp', 'vixforge', 'barbervix', 'suporte', 'status', 'static', 'cdn', 'ws', 'tv', 'painel', 'login', 'entrar'],
];
