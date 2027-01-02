<?php

namespace App\Domain\Documents;

use App\Domain\Actions\ActionContext;
use App\Domain\Documents\Events\DocumentOwner;
use App\Domain\Events\EventType;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Kořen dokladu (CONTEXT: Doklad; ADR 0003). Koncept se dá měnit i smazat a nemá číslo; vystavením
 * dostane číslo z řady svého typu (`series_id`, `number`), snapshot stran a součtů a pečeť a od té doby
 * se nemění (hlídá to i databáze). Verze agregátu
 * chrání příkazy (ADR 0038). Typ je jméno modulu z `DocumentTypes`, stav úhrady se sem nepíše.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $job_id zakázka dokladu; bez ní patří doklad přímo člověku `person_id` (ADR 0002, #1884)
 * @property string|null $person_id člověk dokladu bez zakázky; doklad u zakázky ho nemá (CHECK `documents_customer_check`)
 * @property string $doc_type
 * @property string $state
 * @property int $version
 * @property string|null $series_id
 * @property int|null $number
 * @property Carbon|null $issued_at
 * @property string|null $original_document_id
 * @property string|null $quote_id přijatá nabídka, ze které faktura převzala položky a slevy (#2563); jinak `null`
 * @property string|null $taxable_date den plnění (CONTEXT: Datum plnění), `Y-m-d`
 * @property string|null $issue_date den vystavení v časovém pásmu firmy v okamžiku vystavení, `Y-m-d`
 * @property string|null $due_date splatnost (CONTEXT: Splatnost): den vystavení plus lhůta, `Y-m-d`
 * @property string|null $payment_method způsob platby z `PaymentMethod`
 * @property string|null $price_basis jméno modulu z `PriceBases`
 * @property string|null $correction_reason důvod opravy dokladu, který opravuje jiný (§ 45 ZDPH); jinak `null`
 * @property array<string, mixed>|null $supplier_snapshot dodavatel v okamžiku vystavení
 * @property array<string, mixed>|null $buyer_snapshot odběratel v okamžiku vystavení (CONTEXT: Odběratel)
 * @property array<string, mixed>|null $totals součty z `DocumentTotals`, už se nepřepočítají
 * @property int|null $seal_no pořadí v řetězu pečetí firmy
 * @property string|null $seal_hash pečeť (CONTEXT: Pečeť)
 * @property string|null $prev_seal_hash pečeť předchozího dokladu firmy
 * @property list<array<string, mixed>>|null $discounts slevy, jak je řemeslník řekl ({@see AppliedDiscount::data()}, #2563); řádky slev z nich dopočítá zápis konceptu
 */
final class Document extends Model
{
    use BelongsToCompany, HasUuids;

    /** Druh záznamu šuplíku, pod kterým jde vystavená faktura číst; adresa je `invoices/{id}`. */
    public const string INVOICE_RECORD_KIND = 'invoices';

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
            'discounts' => 'array',
            'seal_no' => 'integer',
        ];
    }

    /**
     * Slevy dokladu, jak je řemeslník řekl; co z uloženého nejde přečíst, mezi nimi není.
     *
     * @return list<AppliedDiscount>
     */
    public function discounts(): array
    {
        return array_values(array_filter(array_map(AppliedDiscount::from(...), $this->discounts ?? [])));
    }

    /**
     * Událost s vazbou na zakázku nebo člověka dokladu ({@see DocumentOwner}) a typem dokladu, bez obsahu, a výsledek akce.
     *
     * @param  class-string<EventType>  $event
     * @param  array<string, mixed>  $payload  další pole schématu události (čísla, vazby, kódy změn), bez obsahu dokladu
     * @return array{document_id: string, version: int}
     */
    public function recorded(ActionContext $context, string $event, array $payload = []): array
    {
        $context->record($event, $this->id, [...DocumentOwner::of($this), 'doc_type' => $this->doc_type, ...$payload]);

        return ['document_id' => $this->id, 'version' => $this->version];
    }
}
