<?php

namespace App\Support\Database;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\PostgresConnection;

/**
 * Datas enviadas ao banco viram UTC antes de formatar.
 *
 * O formato padrão do Laravel ("Y-m-d H:i:s") descarta o fuso: um início de dia no fuso da unidade
 * (00:00 −03:00) seria lido pelo PostgreSQL como 00:00 UTC, deslocando a janela em 3 horas.
 */
final class UtcPostgresConnection extends PostgresConnection
{
    /**
     * @param  array<int|string, mixed>  $bindings
     * @return array<int|string, mixed>
     */
    public function prepareBindings(array $bindings)
    {
        foreach ($bindings as $key => $value) {
            if ($value instanceof DateTimeInterface && $value->getOffset() !== 0) {
                $bindings[$key] = DateTimeImmutable::createFromInterface($value)->setTimezone(new DateTimeZone('UTC'));
            }
        }

        return parent::prepareBindings($bindings);
    }
}
