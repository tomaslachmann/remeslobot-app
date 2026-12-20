<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\Sources\KeptSources;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Quantity\Quantity;

/**
 * Položky, které čekající koncept měl a nový úplný seznam z `propose_invoice` nemá (review #1658 S1, rozhodnutí
 * orchestrátora: vzor `REPLACED` u dobropisu). Dřívější výsledky Bára vidí jen v okně paměti nástrojů (#1660) a koncept
 * může být starší, takže z věty „přidej ještě…“ může poslat jen novou položku; výčet jí řekne, co z konceptu zmizelo, aby to řemeslníkovi řekla
 * nebo poslala seznam znovu celý. Položka zůstala, když nový seznam má dosud nespárovanou položku se stejným názvem a stejnou
 * položkou ceníku ({@see DraftLine::changedFields()}); jiná cena nebo množství je úprava, ne zmizení. Údaje jsou z konceptu,
 * nic se nepočítá. U přeúčtované položky výčet řekne, odkud byla (#1464), a zdroj, který zmizel u položky, která zůstala
 * ({@see KeptSources::lost()}), řekne zvlášť.
 */
final class ReplacedLines
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Čekající koncept měl i položky, které v novém seznamu nejsou, a ty z něj zmizely: %s. Seznam položek nahrazuje celý koncept; jestli mají platit i ty, řekni to řemeslníkovi a pošli propose_invoice znovu se všemi položkami najednou.';

    /** Zdroj zmizel u položky, která zůstala (#1464). TODO(#746): změna textu pro model bez evalu. */
    public const string LOST = ' Položka „%s“ už není vedená jako %s; řekni to řemeslníkovi a zeptej se, jestli to tak má být.';

    /** Pole, podle kterých je položka v novém seznamu „táž“. */
    private const array IDENTITY = ['name', 'price_list_item_id'];

    /**
     * Věta o zmizelých položkách, nebo prázdný text.
     *
     * @param  list<DraftLine>  $before  položky konceptu před zápisem
     * @param  list<DraftLine>  $after  nový úplný seznam
     * @param  string  $said  věta s výčtem v `%s`; nabídka (`draft_quote`, #1529) má svou
     */
    public static function sentence(array $before, array $after, string $said = self::SAID): string
    {
        // Páruje jedna k jedné: spárovaný nový řádek už nedrží další starý téhož názvu (dvě etapy „Práce“, review #1658 k2 L1).
        $unpaired = $after;
        $missing = $before;
        // Napřed páry i s týmž zdrojem (#1464), ať se dvě „Dlažby“ ze dvou účtenek nespárují křížem; pak jen podle názvu.
        foreach ([[...self::IDENTITY, DraftLine::SOURCE], self::IDENTITY] as $identity) {
            foreach ($missing as $index => $old) {
                $pair = array_key_first(array_filter($unpaired, fn (DraftLine $new) => array_intersect($identity, $new->changedFields($old)) === []));
                if ($pair !== null) {
                    unset($unpaired[$pair], $missing[$index]);
                }
            }
        }
        $from = InvoiceDraftFacts::origins($before);
        // Zdroj, který zmizel u položky, která zůstala (nešel jednoznačně přiřadit, #1464): Bára se to dozví a zeptá se.
        $stayed = array_diff_key(KeptSources::lost($before, $after), $missing);
        $lost = array_map(fn (DraftLine $line, int $index) => sprintf(self::LOST, $line->name, $from[$index] ?? ''), $stayed, array_keys($stayed));
        $spoken = array_map(fn (DraftLine $line, int $index) => self::spoken($line, $from[$index] ?? null), $missing, array_keys($missing));

        return ($missing === [] ? '' : sprintf($said, implode('; ', $spoken))).implode('', $lost);
    }

    private static function spoken(DraftLine $line, ?string $from): string
    {
        return sprintf('%s, %s %s × %s', $line->name, (new Quantity((float) $line->quantity))->decimal(), $line->unit->label(), SpokenAmount::of($line->unitPrice)).($from === null ? '' : ", {$from}");
    }
}
