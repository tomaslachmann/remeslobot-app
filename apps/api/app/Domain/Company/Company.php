<?php

namespace App\Domain\Company;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Firma (CONTEXT: Firma). Všechna data patří právě jedné firmě.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $timezone
 * @property string $mode
 */
final class Company extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'vat_payer' => 'boolean',
            'version' => 'integer',
        ];
    }
}
