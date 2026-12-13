<?php

namespace App\Domain\People\Identifiers;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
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
 * @property CarbonImmutable|null $complained_at stížnost příjemce u poskytovatele jako na spam (#1594)
 */
final class PersonIdentifier extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'person_identifiers';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['verified' => 'boolean', 'complained_at' => 'immutable_datetime'];
    }
}
