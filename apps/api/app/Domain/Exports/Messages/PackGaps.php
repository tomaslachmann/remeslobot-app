<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;
use App\Domain\Documents\Document;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\CompanyExport;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Closure;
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
    /** Co nákladu chybí, když jeho datum nákupu není jasné. */
    public const string DATE = 'datum';

    /** Kolik záznamů vyjmenuje; zbytek jen spočítá, ostatní mají poznámku v tabulkách balíku. */
    private const int SHOWN = 10;

    private const int NAME_LENGTH = 60;

    /** Něco chybí, ale u žádného záznamu to zapsané není. */
    private const string UNLISTED = 'část podkladů se nepodařilo připravit, která to je, říká seznam v balíku';

    /** Kolik záznamů vyjmenuje karta. */
    private const int SHOWN_ON_CARD = 3;

    /**
     * „doklad 2026000001: chybí PDF“; prázdné, když nechybí nic. Volá se ve firmě exportu.
     *
     * @return list<string>
     */
    public static function of(CompanyExport $export): array
    {
        return self::lines($export, self::SHOWN, ', ostatní najde řemeslník v poznámkách tabulek v balíku', self::cost(...));
    }

    /**
     * Totéž pro kartu poslání (#2442): kratší výčet a náklad jen s částkou a dnem. Popis nákladu může jmenovat zákazníka a
     * karta v rozhovoru řemeslníka jeho ID nenese, takže by ho výmaz člověka na ní nenašel (ADR 0040).
     *
     * @return list<string>
     */
    public static function onCard(CompanyExport $export): array
    {
        return self::lines($export, self::SHOWN_ON_CARD, ', ostatní mají poznámku v tabulkách balíku', self::costFacts(...));
    }

    /**
     * @param  Closure(Cost): string  $cost
     * @return list<string>
     */
    private static function lines(CompanyExport $export, int $shown, string $rest, Closure $cost): array
    {
        $items = DB::table('company_export_items')->where('export_id', $export->id)->whereRaw("missing <> '[]'::jsonb")
            ->orderBy('item_type')->orderBy('item_id')->get(['item_type', 'item_id', 'missing']);
        $lines = [];
        $files = 0;
        foreach ($items as $index => $item) {
            /** @var list<string> $missing */
            $missing = json_decode(Arr::string((array) $item, 'missing'), true, flags: JSON_THROW_ON_ERROR);
            // Nejasné datum nákladu není věc, která se do archivu nedostala, takže ho počet na exportu nezná.
            $files += count(array_diff($missing, [self::DATE]));
            if ($index < $shown) {
                $lines[] = self::named(Arr::string((array) $item, 'item_type'), Arr::string((array) $item, 'item_id'), $cost).': '.self::note($missing);
            }
        }
        if ($items->count() > $shown) {
            $lines[] = 'neúplných záznamů je celkem '.$items->count().$rest;
        }

        return $export->missing > $files ? [...$lines, self::UNLISTED] : $lines;
    }

    /**
     * Co záznamu chybí: „chybí PDF, údaje“; stejně v tabulkách balíku i pro řemeslníka.
     *
     * @param  list<string>  $missing
     */
    public static function note(array $missing): string
    {
        return $missing === [] ? '' : 'chybí '.implode(', ', $missing);
    }

    /** @param  Closure(Cost): string  $cost */
    private static function named(string $type, string $id, Closure $cost): string
    {
        return $type === DocumentSubject::NAME
            ? 'doklad '.(ExportArchive::attempt(fn (): ?string => IssuedPayment::numberOf(Document::query()->findOrFail($id))) ?? $id)
            : 'náklad '.$cost(Cost::query()->findOrFail($id));
    }

    /** „200,05 Kč, Hornbach Brno, 12. října“: podle čeho řemeslník náklad pozná. */
    private static function cost(Cost $cost): string
    {
        $name = $cost->supplier ?? CostText::description($cost);

        return self::costFacts($cost, $name === null ? null : Str::limit(trim($name), self::NAME_LENGTH, '…'));
    }

    /** „200,05 Kč, 12. října“, se jménem `$name` mezi nimi. */
    private static function costFacts(Cost $cost, ?string $name = null): string
    {
        return implode(', ', array_filter([
            CostText::amount($cost->total, $cost->currency),
            $name,
            $cost->purchased_on === null ? null : SpokenTime::date(LocalDate::fromString($cost->purchased_on)),
        ])) ?: 'bez údajů';
    }
}
