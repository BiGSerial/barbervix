<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

it('envia ao banco datas com fuso convertidas para UTC (início do dia local não desloca 3 horas)', function () {
    $localMidnight = CarbonImmutable::parse('2027-03-01 00:00:00', 'America/Sao_Paulo');
    $row = DB::selectOne("SELECT ?::timestamptz AT TIME ZONE 'UTC' AS utc", [$localMidnight]);

    expect((string) $row->utc)->toBe('2027-03-01 03:00:00');
});
