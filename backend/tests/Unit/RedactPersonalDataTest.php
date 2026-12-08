<?php

use App\Logging\RedactPersonalData;

it('mascara e-mail, CPF e telefone em texto', function () {
    $text = RedactPersonalData::redactString('Cliente joao.silva@gmail.com, CPF 123.456.789-09, tel (27) 99876-5432 chegou');

    expect($text)->toBe('Cliente [email], CPF [cpf], tel [telefone] chegou');
});

it('omite chaves sensíveis em contexto aninhado', function () {
    $out = RedactPersonalData::redactArray([
        'user_id' => 'abc',
        'payload' => ['email' => 'x@y.com', 'password' => 'segredo', 'latitude' => -20.1, 'note' => 'fone 27999998888'],
    ]);

    expect($out)->toBe([
        'user_id' => 'abc',
        'payload' => ['email' => '[omitido]', 'password' => '[omitido]', 'latitude' => '[omitido]', 'note' => 'fone [telefone]'],
    ]);
});

it('não mascara UUIDs nem valores monetários', function () {
    $text = 'unidade 0193b2a4-7c1e-7d2f-9a3b-1c2d3e4f5a6b total 12345 centavos';

    expect(RedactPersonalData::redactString($text))->toBe($text);
});
