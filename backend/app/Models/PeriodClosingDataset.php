<?php

namespace App\Models;

use App\Domain\Closing\ClosingSnapshot;
use App\Models\Concerns\BelongsToOrganization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Dados congelados de uma versão do encerramento (auditoria do 1.31). Somente inclusão.
 *
 * @property string $id
 * @property string $organization_id
 * @property string $closing_version_id
 * @property string $schema
 * @property string $data JSON canônico cifrado
 * @property string $sha256
 */
class PeriodClosingDataset extends Model
{
    use BelongsToOrganization, HasUuids;

    public const SCHEMA = 'barbervix.closing_dataset.v1';

    public const UPDATED_AT = null;

    protected $guarded = ['id', 'organization_id'];

    protected $hidden = ['data'];

    /** @param  array<string, mixed>  $payload */
    public static function store(PeriodClosingVersion $version, array $payload, string $sha256): self
    {
        $row = new self(['closing_version_id' => $version->id, 'schema' => self::SCHEMA, 'data' => encrypt(ClosingSnapshot::canonical($payload), false), 'sha256' => $sha256]);
        $row->save();

        return $row;
    }

    /**
     * Devolve os dados conferindo o SHA-256 gravado: divergência é falha, nunca dado "quase certo".
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        $json = (string) decrypt($this->data, false);
        if (! hash_equals($this->sha256, hash('sha256', $json))) {
            throw new RuntimeException('closing_dataset_tampered');
        }

        return (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }
}
