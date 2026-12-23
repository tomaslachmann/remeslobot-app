<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\PackCostsPart;
use App\Domain\Exports\Kinds\AccountantPack\PackItems;
use App\Domain\Exports\Parts\Documents\DocumentsPart;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Co v hotovém balíku chybí, slovy pro řemeslníka (#1626; zakladatel 25. 11. 2026, #72: „Bára řekne, co v něm chybí“):
 * po záznamech ze zapsaného obsahu balíku (`company_export_items.missing`), tedy totéž, co stojí v poznámce jeho tabulek.
 * Část, která se nesložila celá, v obsahu není; že ještě něco chybí, řekne počet na exportu.
 */
final class PackGaps
{
    /** Kolik záznamů vyjmenuje; zbytek jen spočítá, celý seznam je v balíku. */
    private const int SHOWN = 10;

    private const int NAME_LENGTH = 60;

    /** Něco chybí, ale u žádného záznamu to zapsané není. */
    private const string UNLISTED = 'část podkladů se nepodařilo připravit, která to je, říká seznam v balíku';

    /**
     * „doklad 2026000001: chybí PDF“; prázdné, když nechybí nic. Volá se ve firmě exportu.
     *
     * @return list<string>
     */
    public static function of(CompanyExport $export): array
    {
        $items = DB::table('company_export_items')->where('export_id', $export->id)->whereRaw("missing <> '[]'::jsonb")
            ->orderBy('item_type')->orderBy('item_id')->get(['item_type', 'item_id', 'missing']);
        $lines = [];
        $files = 0;
        foreach ($items as $index => $item) {
            /** @var list<string> $missing */
            $missing = json_decode(Arr::string((array) $item, 'missing'), true, flags: JSON_THROW_ON_ERROR);
            // Nejasné datum nákladu není věc, která se do archivu nedostala, takže ho počet na exportu nezná.
            $files += count(array_diff($missing, [PackCostsPart::DATE]));
            if ($index < self::SHOWN) {
                $lines[] = self::named($export->company_id, Arr::string((array) $item, 'item_type'), Arr::string((array) $item, 'item_id')).': '.PackItems::note($missing);
            }
        }
        if ($items->count() > self::SHOWN) {
            $lines[] = 'neúplných záznamů je celkem '.$items->count().', všechny jsou v seznamu v balíku';
        }

        return $export->missing > $files ? [...$lines, self::UNLISTED] : $lines;
    }

    private static function named(string $companyId, string $type, string $id): string
    {
        return $type === DocumentSubject::NAME ? 'doklad '.DocumentsPart::numberOf($companyId, $id) : 'náklad '.self::cost($id);
    }

    /** „200,05 Kč, Hornbach Brno, 12. října“: podle čeho řemeslník náklad pozná. */
    private static function cost(string $id): string
    {
        $cost = Cost::query()->findOrFail($id);
        $name = $cost->supplier ?? CostText::description($cost);

        return implode(', ', array_filter([
            CostText::amount($cost->total, $cost->currency),
            $name === null ? null : Str::limit(trim($name), self::NAME_LENGTH, '…'),
            $cost->purchased_on === null ? null : SpokenTime::date(LocalDate::fromString($cost->purchased_on)),
        ])) ?: 'bez údajů';
    }
}
