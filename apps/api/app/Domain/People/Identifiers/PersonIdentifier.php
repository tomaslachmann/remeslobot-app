<?php

namespace App\Domain\People\Identifiers;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Identifikátor člověka (`person_identifiers`, CONTEXT: Identifikátor). Hodnota je
 * normalizovaná podle druhu a ve firmě patří nejvýš jednomu člověku.
 *
 * @property string $id
 * @property string $company_id
 * @property string $person_id
 * @property string $type
 * @property string $value_normalized
 * @property bool $verified
 */
final class PersonIdentifier extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_identifiers';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['verified' => 'boolean'];
    }
}
