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
    ],
];
