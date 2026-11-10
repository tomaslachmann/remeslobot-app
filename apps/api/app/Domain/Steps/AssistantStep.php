<?php

namespace App\Domain\Steps;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Krok parťáka v deníku (CONTEXT: Krok, Deník), kořen agregátu. Vzniká jen přes {@see Steps}.
 *
 * @property string $id
 * @property string $company_id
 * @property StepKind $kind
 * @property string|null $deferred_command
 * @property array<string, mixed>|null $result
 * @property string|null $proposal_id
 * @property string|null $action_invocation_id
 * @property string|null $turn_id
 * @property string $local_date
 * @property int $version
 * @property CarbonInterface $created_at
 */
final class AssistantStep extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'assistant_steps';

    protected $guarded = [];

    /** Čas s mikrosekundami: deník se řadí od nejnovějšího. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'kind' => StepKind::class,
            'result' => 'array',
            'version' => 'integer',
        ];
    }
}
