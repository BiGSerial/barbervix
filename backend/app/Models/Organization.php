<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 * @property string $slug
 * @property string $status
 */
class Organization extends Model
{
    use HasUuids;

    public const STATUS_ACTIVE = 'active';

    protected $fillable = ['name', 'slug', 'status'];

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }
}
