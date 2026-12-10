<?php

return [
    // Simulador de cobrança externa (1.33a). Só para desenvolvimento/demonstração: recusado em produção
    // mesmo se ligado. Não fala com nenhuma operadora e não move dinheiro.
    'simulator' => (bool) env('CHECKOUT_SIMULATOR', false),
    // Validade de uma tentativa pendente.
    'attempt_minutes' => 10,
];
