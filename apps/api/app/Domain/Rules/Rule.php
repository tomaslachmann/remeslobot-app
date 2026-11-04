<?php

namespace App\Domain\Rules;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Dohoda (CONTEXT: Dohoda, v kódu pravidlo): identita a kořen agregátu. Obsah je v neměnných
 * verzích ({@see RuleVersion}); mění se jen akcemi modulu.
 *
 * @property string $id
 * @property string $company_id
 * @property RuleState $state
 * @property int $version
 */
final class Rule extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'rules';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'state' => RuleState::class,
            'version' => 'integer',
        ];
    }
}
