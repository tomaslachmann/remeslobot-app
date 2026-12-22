<?php

namespace App\Domain\Costs\Receipts\Billing;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Documents\Drafts\Sources\BilledCosts;

/**
 * Nákupy z účtenek, které nejsou na žádné faktuře (#1466, story #65 UC-9): jedna definice „zapomenutého materiálu“
 * pro výsledek faktury i pro složku zakázky (#1550). Co je přeúčtované, říká {@see BilledCosts}. Volá se ve firmě nákladu.
 *
 * @phpstan-import-type StoredLine from ReceiptLines
 * @phpstan-import-type Billed from BilledCosts
 */
final class UnbilledPurchases
{
    /**
     * Účtenky zakázky `$jobId`, o jejichž přeúčtování řemeslník nerozhodl: platný náklad s dokladem, bez volby „jen
     * náklad“ (`cost_only`), ze kterého něco na faktuře není. `items` jsou volné položky; prázdné u účtenky, jejíž
     * položky zatím nikdo nečetl. Zbude-li z účtenky jen sleva (záporná položka), materiál to není.
     *
     * @return list<array{cost: Cost, items: list<StoredLine>}>
     */
    public static function undecidedOf(string $jobId): array
    {
        $costs = Cost::query()->where('job_id', $jobId)->whereNull('cancelled_at')->whereNotNull('file_id')->where('cost_only', false)
            ->orderBy('purchased_on')->orderBy('id')->get()->values()->all();
        $billed = BilledCosts::lines(array_values(array_map(fn (Cost $cost) => $cost->id, $costs)));
        $undecided = [];
        foreach ($costs as $cost) {
            $items = self::left($cost, $billed);
            if ($items === [] || ($items !== null && array_filter($items, fn (array $item) => $item['total'] === null || $item['total'] > 0) !== [])) {
                $undecided[] = ['cost' => $cost, 'items' => $items];
            }
        }

        return $undecided;
    }

    /**
     * Co z nákladu `$cost` není na žádné faktuře: volné položky účtenky, prázdný seznam u nákladu bez přečtených
     * položek, ze kterého nic přeúčtované není, a `null`, když nezbylo nic.
     *
     * @param  ?list<Billed>  $billed  přeúčtované položky, když je volající už má ({@see BilledCosts::lines()})
     * @return ?list<StoredLine>
     */
    public static function left(Cost $cost, ?array $billed = null): ?array
    {
        $billed = array_filter($billed ?? BilledCosts::lines([$cost->id]), fn (array $row) => BilledCosts::clashes($cost->id, null, $row));
        $items = $cost->file_id === null ? [] : ReceiptLines::stored($cost->id, $cost->file_id);
        if ($items === []) {
            return $billed === [] ? [] : null;
        }
        $free = array_values(array_filter($items, fn (array $item) => array_filter($billed, fn (array $row) => BilledCosts::clashes($cost->id, $item['id'], $row)) === []));

        return $free === [] ? null : $free;
    }
}
