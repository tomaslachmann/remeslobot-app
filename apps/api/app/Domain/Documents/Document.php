<?php

namespace App\Domain\Documents;

use App\Domain\Actions\ActionContext;
use App\Domain\Events\EventType;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Kořen dokladu (CONTEXT: Doklad; ADR 0003). Koncept se dá měnit i smazat a nemá číslo; vystavením
 * dostane číslo z řady svého typu (`series_id`, `number`) a od té doby se nemění. Verze agregátu
 * chrání příkazy (ADR 0038). Typ je jméno modulu z `DocumentTypes`, stav úhrady se sem nepíše.
 *
 * @property string $id
 * @property string $company_id
 * @property string $job_id
 * @property string $doc_type
 * @property string $state
 * @property int $version
 * @property string|null $series_id
 * @property int|null $number
 * @property Carbon|null $issued_at
 * @property string|null $original_document_id
 */
final class Document extends Model
{
    use BelongsToCompany, HasUuids;

    /** Rozpracovaný doklad bez čísla (CONTEXT: Koncept). */
    public const string DRAFT = 'draft';

    /** Doklad s číslem z řady (CONTEXT: Vystavení). */
    public const string ISSUED = 'issued';

    /** Všechny stavy; stejné hodnoty hlídá CHECK `documents_state_check`. */
    public const array STATES = [self::DRAFT, self::ISSUED];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['version' => 'integer', 'number' => 'integer', 'issued_at' => 'immutable_datetime'];
    }

    /**
     * Událost s vazbou na zakázku a typem dokladu, bez obsahu, a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @return array{document_id: string, version: int}
     */
    public function recorded(ActionContext $context, string $event): array
    {
        $context->record($event, $this->id, ['job_id' => $this->job_id, 'doc_type' => $this->doc_type]);

        return ['document_id' => $this->id, 'version' => $this->version];
    }
}
