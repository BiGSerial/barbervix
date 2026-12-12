<?php

/*
 * 1.38: cobrança dos clientes (barbearias) pela BarberVix. Prazos contados a partir do vencimento
 * da cobrança em aberto mais antiga (ver docs/etapa-1/1.38-painel-clientes.md, S).
 */
return [
    'warn_after_days' => (int) env('BILLING_WARN_AFTER_DAYS', 5),
    'read_only_after_days' => (int) env('BILLING_READ_ONLY_AFTER_DAYS', 15),
    'usage_retention_days' => 400,
    // "Hoje" da cobrança (vencimentos e prazos são datas, não instantes).
    'timezone' => 'America/Sao_Paulo',
];
