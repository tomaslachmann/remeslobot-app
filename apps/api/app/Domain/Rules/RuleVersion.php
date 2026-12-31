<?php

namespace App\Domain\Rules;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Neměnná verze dohody (datový model §6): druh, parametry druhu, rozsah, kanonická věta, původ,
 * potvrzení a platnost (`valid_during`, `tstzrange`). Nahrazení jen ukončí platnost; jinou změnu
 * odmítne trigger `rule_versions_immutable`.
 *
 * @property string $id
 * @property string $company_id
 * @property string $rule_id
 * @property string $kind
 * @property string $params JSON objekt parametrů druhu
 * @property string $scope_type
 * @property string $scope_id
 * @property string $canonical_sentence
 * @property RuleOrigin $origin
 * @property string|null $origin_ref
 * @property string $confirmed_by
 * @property string|null $supersedes_id
 * @property string|null $signed_key_fingerprint otisk klíče zařízení, které dohodu podepsalo (#1617)
 * @property list<string> $settles ID verzí, u kterých řemeslník ve střetu s touhle řekl „jednej sama“ (#2470)
 */
final class RuleVersion extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'rule_versions';

    protected $guarded = [];

    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'origin' => RuleOrigin::class,
            'confirmed_at' => 'immutable_datetime',
            'settles' => 'array',
        ];
    }
}
