<?php

return [
    'nfse' => [
        // Esquemas oficiais (XSD) da NFS-e Nacional. Não ficam no repositório: instalar com
        // `php artisan barbervix:nfse-schemas`, que confere o SHA-256 fixado abaixo.
        'schema_version' => '1.02',
        'schema_path' => env('NFSE_SCHEMA_PATH', storage_path('app/fiscal/nfse/1.02')),
        'schema_url' => 'https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/esquemas-xsd-v1.02-20261208.zip',
        'schema_sha256' => '1674752917cda3f7d7ba318c4550e2dd9a1c5af93009680f24f42616db4529e3',
        'app_version' => 'BarberVix-1.32',

        // Transmissão real ao Sistema Nacional: desligada até a homologação com emitente autorizado.
        // Produção exige, além disso, a segunda chave (NFSE_PRODUCTION_ENABLED) — nunca em teste.
        'transmission_enabled' => (bool) env('NFSE_TRANSMISSION_ENABLED', false),
        'production_enabled' => (bool) env('NFSE_PRODUCTION_ENABLED', false),

        // Endereços oficiais (gov.br/nfse › "APIs - Prod. Restrita e Produção", consulta em 10/12/2026).
        // Base dos caminhos do manual (POST /nfse, GET /dps/{id}, ...). Só estes hosts são aceitos.
        'endpoints' => [
            'homologation' => [
                'sefin' => env('NFSE_SEFIN_URL_HOMOLOGATION', 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional'),
                'adn' => env('NFSE_ADN_URL_HOMOLOGATION', 'https://adn.producaorestrita.nfse.gov.br/contribuintes'),
                'parameters' => env('NFSE_PARAMS_URL_HOMOLOGATION', 'https://adn.producaorestrita.nfse.gov.br/parametrizacao'),
            ],
            'production' => [
                'sefin' => env('NFSE_SEFIN_URL_PRODUCTION', 'https://sefin.nfse.gov.br/SefinNacional'),
                'adn' => env('NFSE_ADN_URL_PRODUCTION', 'https://adn.nfse.gov.br/contribuintes'),
                'parameters' => env('NFSE_PARAMS_URL_PRODUCTION', 'https://adn.nfse.gov.br/parametrizacao'),
            ],
        ],
        'allowed_hosts' => ['sefin.producaorestrita.nfse.gov.br', 'adn.producaorestrita.nfse.gov.br', 'sefin.nfse.gov.br', 'adn.nfse.gov.br'],
        'connect_timeout' => 10,
        'timeout' => 30,
        'max_response_bytes' => 10 * 1024 * 1024,
        'max_xml_bytes' => 5 * 1024 * 1024,

        // Assinatura XMLDSig. Padrão do Manual Integrado oficial (enveloped, C14N, RSA-SHA1/SHA1).
        // "sha256" (RSA-SHA256, C14N exclusiva) fica disponível para quando a homologação confirmar.
        'signature_profile' => env('NFSE_SIGNATURE_PROFILE', 'manual'),

        // Raízes ICP-Brasil (PEM) para conferir a cadeia do certificado; sem elas, só avisa.
        'icp_roots_path' => env('FISCAL_ICP_ROOTS_PATH'),

        // Consulta pública do QR Code do DANFSe (NT 008, item 2.4.3)
        'public_query_url' => 'https://www.nfse.gov.br/ConsultaPublica/?tpc=1&chave=',
    ],

    // Chave própria (base64, 32 bytes) que cifra o certificado A1 e a senha. Nunca a APP_KEY.
    'certificate_key' => env('FISCAL_CERT_KEY'),
];
