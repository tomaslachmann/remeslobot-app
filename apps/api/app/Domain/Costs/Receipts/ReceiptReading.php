<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Time\LocalDate;

/**
 * Účtenka, jak ji přečetl model (#504): výstupní schéma ({@see self::schema()}) a jeho převod na
 * náklad. Čísla, datum a zakázku dává model ve struktuře; kód je jen validuje stejnými mezemi jako
 * akce ({@see RecordCost}) a co neprojde, nezahodí potichu, ale označí jako nejasné, aby se Bára
 * zeptala. Text účtenky kód nečte (ADR 0041). Částky model opisuje jako číslo, jak zní, i v cizí měně, a převádí je
 * jen {@see MoneyInput} (#2080): dál jdou v nejmenší jednotce měny.
 *
 * Zakázku model vybírá jen z nabídnutých otevřených zakázek firmy; jiné ID je nejasná zakázka.
 * „Režie“ je účtenka, která k žádné zakázce nepatří (zakladatel 23. 11. 2026, #505).
 *
 * @phpstan-type ReceiptSnapshot array{bool, ?string, ?string, ?int, ?string, ?int, ?string, list<string>, ?string}
 */
final readonly class ReceiptReading
{
    private const array ASSIGNMENTS = ['job', 'overhead', 'unclear'];

    /**
     * @param  list<string>  $unclear  kódy z {@see RecordCost::CLARIFIABLE}
     */
    private function __construct(
        public bool $isReceipt,
        public ?string $supplier,
        public ?string $purchasedOn,
        public ?int $total,
        public ?string $currency,
        public ?int $vatAmount,
        public ?string $jobId,
        public array $unclear,
        public ?string $supplierIco = null,
        public bool $ownDocument = false,
    ) {}

    /** @return ReceiptSnapshot */
    public function snapshot(): array
    {
        return [$this->isReceipt, $this->supplier, $this->purchasedOn, $this->total, $this->currency, $this->vatAmount, $this->jobId, $this->unclear, $this->supplierIco];
    }

    /** @param ReceiptSnapshot $fields */
    public static function restore(array $fields): self
    {
        return new self(...$fields);
    }

    public static function schema(): string
    {
        $nullable = fn (string $type, string $description): array => ['type' => [$type, 'null'], 'description' => $description];

        return json_encode(StrictSchema::object([
            'is_receipt' => ['type' => 'boolean', 'description' => 'Je na fotce doklad o nákupu (účtenka, paragon, faktura)?'],
            'supplier' => $nullable('string', 'Prodejce, jak je na dokladu; null, když ho nepřečteš jistě.'),
            'supplier_ico' => $nullable('string', 'IČO prodejce (toho, kdo doklad vystavil), ne odběratele; null, když na dokladu není nebo ho nepřečteš jistě.'),
            'purchased_on' => $nullable('string', 'Den nákupu RRRR-MM-DD; null, když ho nepřečteš jistě.'),
            'total' => MoneyInput::schema('Celková zaplacená částka, jak je na dokladu; null, když ji nepřečteš jistě.', nullable: true),
            'currency' => $nullable('string', 'Měna jako kód ISO 4217 (CZK, EUR); null, když ji nepoznáš.'),
            'vat_amount' => MoneyInput::schema('DPH celkem, jen když je na dokladu čitelná; jinak null.', nullable: true),
            'job' => ['type' => 'string', 'enum' => self::ASSIGNMENTS, 'description' => 'job: patří k jedné nabídnuté zakázce; overhead: k žádné zakázce (režie); unclear: nevíš.'],
            'job_id' => $nullable('string', 'ID nabídnuté zakázky, když job je job; jinak null.'),
        ]), StrictSchema::JSON_FLAGS);
    }

    /**
     * Přečtená účtenka z výstupu podle schématu; `null`, když výstup schématu typově neodpovídá.
     * Částka nebo DPH, která nejde převést ({@see MoneyInput::minorUnits()}: víc než dvě desetinná místa, záporná), je jen
     * nejasná částka.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $offeredJobIds  otevřené zakázky firmy, které model dostal
     * @param  LocalDate  $today  dnešek firmy: nákup po něm je špatně přečtené datum
     */
    public static function fromFields(array $fields, array $offeredJobIds, LocalDate $today): ?self
    {
        $isReceipt = $fields['is_receipt'] ?? null;
        $assignment = $fields['job'] ?? null;
        $strings = array_map(fn (string $key): mixed => $fields[$key] ?? null, ['supplier' => 'supplier', 'purchased_on' => 'purchased_on', 'currency' => 'currency', 'job_id' => 'job_id', 'supplier_ico' => 'supplier_ico']);
        if (! is_bool($isReceipt) || ! in_array($assignment, self::ASSIGNMENTS, true)
            || array_filter($strings, fn (mixed $value): bool => $value !== null && ! is_string($value)) !== []) {
            return null;
        }
        /** @var array{supplier: ?string, purchased_on: ?string, currency: ?string, job_id: ?string, supplier_ico: ?string} $strings */
        $supplier = $strings['supplier'] === null ? null : trim($strings['supplier']);
        // Latinka všude (#1209): dodavatele v jiném písmu se Bára zeptá, nepřepisuje ho.
        $supplier = $supplier !== null && RecordCost::acceptsSupplier($supplier) && LatinOnly::in($supplier) === null ? $supplier : null;
        $date = RecordCost::acceptsDate($strings['purchased_on'], $today) ? $strings['purchased_on'] : null;
        $currency = RecordCost::acceptsCurrency($strings['currency']) ? $strings['currency'] : null;
        [$total, $vat] = self::amounts($fields['total'] ?? null, $fields['vat_amount'] ?? null);
        $jobId = $strings['job_id'] === null ? null : strtolower($strings['job_id']);
        $jobUnclear = $assignment === 'unclear' || ($assignment === 'job' && ! in_array($jobId, array_map(strtolower(...), $offeredJobIds), true));
        $jobId = $assignment === 'job' && ! $jobUnclear ? $jobId : null;

        $values = ['supplier' => $supplier, 'purchased_on' => $date, 'total' => $total, 'currency' => $currency];
        $unclear = array_keys(array_filter($values, fn (mixed $value): bool => $value === null));
        if ($jobUnclear) {
            $unclear[] = 'job';
        }

        return new self($isReceipt, $supplier, $date, $total, $currency, $vat, $jobId, $unclear, self::ico($strings['supplier_ico']));
    }

    /**
     * Částka a DPH podle mezí akce, převedené na nejmenší jednotku měny. DPH vyšší než částka je nejspíš špatně
     * přečtená částka (useknutá číslice): částka jde k upřesnění a DPH se zahodí (orchestrátor 23. 11.,
     * review #1416 S1). Na DPH samotnou se Bára neptá, je jen „pokud čitelná“ a daň Bára neřeší.
     *
     * @return array{?int, ?int}
     */
    private static function amounts(mixed $total, mixed $vat): array
    {
        $total = MoneyInput::minorUnits($total);
        $total = $total !== null && RecordCost::acceptsAmounts($total, null) ? $total : null;
        $vat = MoneyInput::minorUnits($vat);
        if ($total !== null && $vat !== null && ! RecordCost::acceptsAmounts($total, $vat)) {
            return [null, null];
        }

        return [$total, $vat !== null && RecordCost::acceptsAmounts(null, $vat) ? $vat : null];
    }

    /**
     * Čtení pro firmu s IČO `$ico`: doklad, který vystavila ona sama, není nákup (#63), takže z něj náklad nevznikne ani se
     * k žádnému nepřipojí. Rozhoduje jen shoda IČO; když na dokladu nebo u firmy chybí, čtení zůstává, jak je.
     */
    public function forCompany(?string $ico): self
    {
        return $ico !== null && $this->supplierIco === $ico
            ? new self(false, $this->supplier, $this->purchasedOn, $this->total, $this->currency, $this->vatAmount, $this->jobId, $this->unclear, $this->supplierIco, true)
            : $this;
    }

    private static function ico(?string $read): ?string
    {
        try {
            return $read === null ? null : Ico::parse($read)->value;
        } catch (InvalidIco) {
            return null;
        }
    }

    /**
     * Zakázku řekl řemeslník sám (`read_receipt` s `job_id`, #504 B2): přebije, co přiřadil model, a nejasná
     * už není. Že zakázka ve firmě je, ověřil volající.
     */
    public function forJob(string $jobId): self
    {
        return new self($this->isReceipt, $this->supplier, $this->purchasedOn, $this->total, $this->currency, $this->vatAmount, $jobId, array_values(array_diff($this->unclear, ['job'])), $this->supplierIco, $this->ownDocument);
    }

    /** Zápis účtenky z fotky `$fileId` jako nákladu. */
    public function toCost(string $fileId): RecordCost
    {
        return new RecordCost(CostOrigin::ReceiptPhoto, $fileId, $this->jobId, $this->supplier, $this->purchasedOn, $this->total, $this->currency, $this->vatAmount, $this->unclear);
    }
}
