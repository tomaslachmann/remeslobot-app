<?php

namespace App\Domain\Documents;

use App\Domain\Actions\ActionContext;
use App\Domain\Events\EventType;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Carbon;

/**
 * Kořen dokladu (CONTEXT: Doklad; ADR 0003). Koncept se dá měnit i smazat a nemá číslo; vystavením
 * dostane číslo z řady svého typu (`series_id`, `number`), snapshot stran a součtů a pečeť a od té doby
 * se nemění (hlídá to i databáze). Verze agregátu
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
 * @property string|null $taxable_date den plnění (CONTEXT: Datum plnění), `Y-m-d`
 * @property string|null $issue_date den vystavení v časovém pásmu firmy v okamžiku vystavení, `Y-m-d`
 * @property string|null $due_date splatnost (CONTEXT: Splatnost): den vystavení plus lhůta, `Y-m-d`
 * @property string|null $payment_method způsob platby z `PaymentMethod`
 * @property string|null $price_basis jméno modulu z `PriceBases`
 * @property array<string, mixed>|null $supplier_snapshot dodavatel v okamžiku vystavení
 * @property array<string, mixed>|null $buyer_snapshot odběratel v okamžiku vystavení (CONTEXT: Odběratel)
 * @property array<string, mixed>|null $totals součty z `DocumentTotals`, už se nepřepočítají
 * @property int|null $seal_no pořadí v řetězu pečetí firmy
 * @property string|null $seal_hash pečeť (CONTEXT: Pečeť)
 * @property string|null $prev_seal_hash pečeť předchozího dokladu firmy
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
        return [
            'version' => 'integer',
            'number' => 'integer',
            'issued_at' => 'immutable_datetime',
            'supplier_snapshot' => 'array',
            'buyer_snapshot' => 'array',
            'totals' => 'array',
            'seal_no' => 'integer',
        ];
    }

    /**
     * Zákazník zakázky dokladu, ke hledání dokladů podle jména v šuplíku (`InvoicesRecordKind`); co je na dokladu
     * napsané, nese snímek odběratele.
     *
     * @return HasOneThrough<Person, Job, $this>
     */
    public function customer(): HasOneThrough
    {
        return $this->hasOneThrough(Person::class, Job::class, 'id', 'id', 'job_id', 'customer_person_id');
    }

    /**
     * Událost s vazbou na zakázku a typem dokladu, bez obsahu, a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @param  array<string, int>  $payload  další pole schématu události, bez obsahu dokladu
     * @return array{document_id: string, version: int}
     */
    public function recorded(ActionContext $context, string $event, array $payload = []): array
    {
        $context->record($event, $this->id, ['job_id' => $this->job_id, 'doc_type' => $this->doc_type, ...$payload]);

        return ['document_id' => $this->id, 'version' => $this->version];
    }
}
