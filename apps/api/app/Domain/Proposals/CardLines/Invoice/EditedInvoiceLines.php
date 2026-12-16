<?php

namespace App\Domain\Proposals\CardLines\Invoice;

use App\Domain\Actions\Rejection;
use App\Domain\Crystallization\Values\Price\PriceOrigin;
use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Units\Unit;

/**
 * Položky konceptu faktury z úpravy na kartě (#1490): karta ukazuje u položky název, množství, jednotku, cenu za
 * jednotku a sazbu, řemeslník je přepíše a aplikace pošle všechny položky karty v jejich pořadí. Původ a odkaz do
 * ceníku karta nenese, ty zůstanou z položky konceptu na stejném místě. Tvar a meze hodnot (název, kladné množství,
 * cena v mezích, sazba, kterou firma smí použít) tady nikdo neověřuje: ověří je úprava konceptu
 * ({@see DraftLines::priced()}) stejně jako u úpravy větou.
 *
 * Pravidla převodu podle položek z věty (`SaidInvoiceLines`): přepsaná cena nebo jednotka položky z ceníku je řečená
 * cena (`said`); jiná jednotka je jiná položka, takže odkaz do ceníku odpadne. Sazba z karty je sazba, kterou řemeslník
 * viděl a poslal: i stejný kód jako odhad je jeho potvrzení, takže odhad po úpravě na kartě odpadne (review mobilního
 * PR #2054: předvybranou odhadnutou sazbu jinak potvrdit nejde).
 */
final class EditedInvoiceLines
{
    public const string COUNT_CHANGED = 'lines_count_changed';

    /**
     * Položky konceptu `$stored` přepsané hodnotami `$edits` v pořadí.
     *
     * @param  list<DraftLine>  $stored
     * @param  list<array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null}>  $edits
     * @return list<DraftLine>
     *
     * @throws Rejection {@see self::COUNT_CHANGED}, když úprava položky přidává nebo ubírá
     */
    public static function of(array $stored, array $edits): array
    {
        if (count($stored) !== count($edits)) {
            throw new Rejection(self::COUNT_CHANGED, 'Na kartě jde položky jen upravit. Přidat nebo odebrat položku jde větou.');
        }

        return array_map(self::line(...), $stored, $edits);
    }

    /**
     * Mění úprava něco proti položkám `$stored`? Stejné položky verzi konceptu neposunou a kartu nenahradí.
     *
     * @param  list<DraftLine>  $stored
     * @param  list<DraftLine>  $edited  stejně dlouhý seznam ({@see self::of()})
     */
    public static function changes(array $stored, array $edited): bool
    {
        return array_filter(array_map(fn (DraftLine $line, DraftLine $before) => $line->changedFields($before), $edited, $stored)) !== [];
    }

    /** @param  array{name: string, quantity: string, unit: string, unit_price: int, vat_code: string|null}  $edit */
    private static function line(DraftLine $stored, array $edit): DraftLine
    {
        // Neznámou jednotku pustí jen chyba volajícího: API jednotku ověří proti výčtu.
        $unit = Unit::from($edit['unit']);
        $sameUnit = $unit === $stored->unit;
        $listed = $stored->origin === PriceOrigin::PriceList->value && $sameUnit && $edit['unit_price'] === $stored->unitPrice;
        $origin = $stored->origin === PriceOrigin::PriceList->value && ! $listed ? PriceOrigin::Said->value : $stored->origin;

        return new DraftLine(
            $edit['name'],
            $edit['quantity'],
            $unit,
            $edit['unit_price'],
            $edit['vat_code'],
            $origin,
            $sameUnit ? $stored->priceListItemId : null,
            false,
        );
    }
}
