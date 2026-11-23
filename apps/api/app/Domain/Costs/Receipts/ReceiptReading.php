<?php

namespace App\Domain\Costs\Receipts;

use App\Domain\Ai\LatinOnly;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;

/**
 * Účtenka, jak ji přečetl model (#504): výstupní schéma ({@see self::schema()}) a jeho převod na
 * náklad. Čísla, datum a zakázku dává model ve struktuře; kód je jen validuje stejnými mezemi jako
 * akce ({@see RecordCost}) a co neprojde, nezahodí potichu, ale označí jako nejasné, aby se Bára
 * zeptala. Text účtenky kód nečte (ADR 0041).
 *
 * Zakázku model vybírá jen z nabídnutých otevřených zakázek firmy; jiné ID je nejasná zakázka.
 * „Režie“ je účtenka, která k žádné zakázce nepatří (zakladatel 23. 11. 2026, #505).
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
    ) {}

    public static function schema(): string
    {
        $nullable = fn (string $type, string $description): array => ['type' => [$type, 'null'], 'description' => $description];

        return json_encode(StrictSchema::object([
            'is_receipt' => ['type' => 'boolean', 'description' => 'Je na fotce doklad o nákupu (účtenka, paragon, faktura)?'],
            'supplier' => $nullable('string', 'Prodejce, jak je na dokladu; null, když ho nepřečteš jistě.'),
            'purchased_on' => $nullable('string', 'Den nákupu RRRR-MM-DD; null, když ho nepřečteš jistě.'),
            'total' => $nullable('integer', 'Celková zaplacená částka v nejmenší jednotce měny (haléře, centy); null, když ji nepřečteš jistě.'),
            'currency' => $nullable('string', 'Měna jako kód ISO 4217 (CZK, EUR); null, když ji nepoznáš.'),
            'vat_amount' => $nullable('integer', 'DPH celkem v nejmenší jednotce měny, jen když je na dokladu čitelná; jinak null.'),
            'job' => ['type' => 'string', 'enum' => self::ASSIGNMENTS, 'description' => 'job: patří k jedné nabídnuté zakázce; overhead: k žádné zakázce (režie); unclear: nevíš.'],
            'job_id' => $nullable('string', 'ID nabídnuté zakázky, když job je job; jinak null.'),
        ]), StrictSchema::JSON_FLAGS);
    }

    /**
     * Přečtená účtenka z výstupu podle schématu; `null`, když výstup schématu typově neodpovídá.
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $offeredJobIds  otevřené zakázky firmy, které model dostal
     */
    public static function fromFields(array $fields, array $offeredJobIds): ?self
    {
        $isReceipt = $fields['is_receipt'] ?? null;
        $assignment = $fields['job'] ?? null;
        $strings = array_map(fn (string $key): mixed => $fields[$key] ?? null, ['supplier' => 'supplier', 'purchased_on' => 'purchased_on', 'currency' => 'currency', 'job_id' => 'job_id']);
        $integers = array_map(fn (string $key): mixed => $fields[$key] ?? null, ['total' => 'total', 'vat_amount' => 'vat_amount']);
        if (! is_bool($isReceipt) || ! in_array($assignment, self::ASSIGNMENTS, true)
            || array_filter($strings, fn (mixed $value): bool => $value !== null && ! is_string($value)) !== []
            || array_filter($integers, fn (mixed $value): bool => $value !== null && ! is_int($value)) !== []) {
            return null;
        }
        /** @var array{supplier: ?string, purchased_on: ?string, currency: ?string, job_id: ?string} $strings */
        /** @var array{total: ?int, vat_amount: ?int} $integers */
        $supplier = $strings['supplier'] === null ? null : trim($strings['supplier']);
        // Latinka všude (#1209): dodavatele v jiném písmu se Bára zeptá, nepřepisuje ho.
        $supplier = $supplier !== null && RecordCost::acceptsSupplier($supplier) && LatinOnly::in($supplier) === null ? $supplier : null;
        $date = RecordCost::acceptsDate($strings['purchased_on']) ? $strings['purchased_on'] : null;
        $currency = RecordCost::acceptsCurrency($strings['currency']) ? $strings['currency'] : null;
        $total = RecordCost::acceptsAmounts($integers['total'], null) ? $integers['total'] : null;
        // DPH je jen „pokud je čitelné“: nesedí-li k částce, nezapíše se a nedoptává se.
        $vat = RecordCost::acceptsAmounts($total, $integers['vat_amount']) ? $integers['vat_amount'] : null;
        $jobId = $strings['job_id'] === null ? null : strtolower($strings['job_id']);
        $jobUnclear = $assignment === 'unclear' || ($assignment === 'job' && ! in_array($jobId, array_map(strtolower(...), $offeredJobIds), true));
        $jobId = $assignment === 'job' && ! $jobUnclear ? $jobId : null;

        $values = ['supplier' => $supplier, 'purchased_on' => $date, 'total' => $total, 'currency' => $currency];
        $unclear = array_keys(array_filter($values, fn (mixed $value): bool => $value === null));
        if ($jobUnclear) {
            $unclear[] = 'job';
        }

        return new self($isReceipt, $supplier, $date, $total, $currency, $vat, $jobId, $unclear);
    }

    /** Zápis účtenky z fotky `$fileId` jako nákladu. */
    public function toCost(string $fileId): RecordCost
    {
        return new RecordCost(CostOrigin::ReceiptPhoto, $fileId, $this->jobId, $this->supplier, $this->purchasedOn, $this->total, $this->currency, $this->vatAmount, $this->unclear);
    }
}
