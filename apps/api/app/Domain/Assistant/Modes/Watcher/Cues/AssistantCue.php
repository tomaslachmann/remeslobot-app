<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Podnět (CONTEXT: Podnět, ADR 0044): důvod, aby se parťák nad subjektem zamyslel. Kořen agregátu,
 * vzniká jen přes {@see Actions\RecordCue}. Tentýž zdroj nezaloží podnět dvakrát (UNIQUE
 * `company_id`, `kind`, `source_ref`).
 *
 * @property string $id
 * @property string $company_id
 * @property string $subject_type
 * @property string $subject_id
 * @property string $kind
 * @property string $source_ref
 * @property CarbonImmutable $due_at
 * @property string $status
 * @property string|null $drop_reason
 * @property string|null $merged_into
 * @property string|null $turn_id
 * @property string $local_date
 */
final class AssistantCue extends Model
{
    use BelongsToCompany, HasUuids;

    /**
     * Podnět z události logu; `source_ref` je ID události.
     * TODO(#223), TODO(#224): s druhou hodnotou enum, `Field::oneOf` a test proti CHECK.
     */
    public const string KIND_EVENT = 'event';

    /**
     * Podnět čeká, až ho vezme myslící tah.
     * TODO(#223), TODO(#224): s druhou hodnotou enum, `Field::oneOf` a test proti CHECK.
     */
    public const string STATUS_PENDING = 'pending';

    protected $table = 'assistant_cues';

    protected $guarded = [];

    /** Čas s mikrosekundami: podněty se řadí podle `due_at`. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return ['due_at' => 'immutable_datetime'];
    }
}
