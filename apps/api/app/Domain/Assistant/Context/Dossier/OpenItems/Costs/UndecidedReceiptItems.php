<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Costs;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\NotShown;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Billing\UnbilledPurchases;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use Carbon\CarbonImmutable;

/**
 * Účtenky zakázky bez rozhodnutí o přeúčtování ve složce (#1550): tentýž výčet jako ve výsledku faktury
 * ({@see UnbilledPurchases::undecidedOf()}), jen jako fakta. `receipt_total` je částka celé účtenky; `partly_billed`
 * říká, že část už na faktuře je, a `unbilled_items` pak jmenuje, co zbývá. Že materiál na faktuře není, to neznamená:
 * mohl se zapsat bez zdroje nebo být v ceně nabídky. Jestli a jak se ozvat, posoudí Bára (ADR 0044).
 *
 * @phpstan-import-type Focus from DossierSubject
 * @phpstan-import-type StoredLine from ReceiptLines
 */
final readonly class UndecidedReceiptItems implements OpenItemSource
{
    public const string NAME = 'undecided_receipts';

    /** Pole poslední položky: kolik dalších účtenek do složky patří, ale nevešlo se. */
    public const string NOT_SHOWN = 'more_receipts_not_shown';

    /** Nejvýš tolik jmen zbylých položek; o dalších řekne počet `unbilled_items_more`. */
    private const int ITEMS = 5;

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if ($focus['job_id'] === null) {
            return [];
        }
        $undecided = UnbilledPurchases::undecidedOf($focus['job_id']);

        return NotShown::mark(array_map(
            fn (array $row): array => $this->row($row['cost'], $row['items'], $row['partly_billed']),
            array_slice($undecided, 0, $limit),
        ), count($undecided), self::NOT_SHOWN);
    }

    /**
     * @param  list<StoredLine>  $items
     * @return array<string, mixed>
     */
    private function row(Cost $cost, array $items, bool $partlyBilled): array
    {
        // Položka s nečitelným názvem jméno nemá.
        $names = array_filter(array_column(array_slice($items, 0, self::ITEMS), 'name'), is_string(...));
        $names = array_values(array_map(fn (string $name): string => CustomerMessages::shortened($name, Dossier::BODY_LENGTH), $names));

        return [
            'cost_id' => $cost->id,
            ...($cost->supplier === null ? [] : Dossier::shortened('supplier', $cost->supplier)),
            ...($cost->purchased_on === null ? [] : ['purchased_on' => $cost->purchased_on]),
            ...($cost->total === null || $cost->currency === null ? [] : ['receipt_total' => SpokenAmount::of($cost->total, $cost->currency)]),
            ...($partlyBilled ? ['partly_billed' => true, 'unbilled_items' => $names] : []),
            ...($partlyBilled && count($items) > self::ITEMS ? ['unbilled_items_more' => count($items) - self::ITEMS] : []),
        ];
    }
}
