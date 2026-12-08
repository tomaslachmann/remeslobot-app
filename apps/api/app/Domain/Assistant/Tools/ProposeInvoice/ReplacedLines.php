<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Quantity\Quantity;

/**
 * Položky, které čekající koncept měl a nový úplný seznam z `propose_invoice` nemá (review #1658 S1, rozhodnutí
 * orchestrátora: vzor `REPLACED` u dobropisu). Dřívější výsledky Bára vidí jen v okně paměti nástrojů (#1660) a koncept
 * může být starší, takže z věty „přidej ještě…“ může poslat jen novou položku; výčet jí řekne, co z konceptu zmizelo, aby to řemeslníkovi řekla
 * nebo poslala seznam znovu celý. Položka zůstala, když nový seznam má dosud nespárovanou položku se stejným názvem a stejnou
 * položkou ceníku ({@see DraftLine::changedFields()}); jiná cena nebo množství je úprava, ne zmizení. Údaje jsou z konceptu,
 * nic se nepočítá.
 */
final class ReplacedLines
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Čekající koncept měl i položky, které v novém seznamu nejsou, a ty z něj zmizely: %s. Seznam položek nahrazuje celý koncept; jestli mají platit i ty, řekni to řemeslníkovi a pošli propose_invoice znovu se všemi položkami najednou.';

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
        $missing = [];
        foreach ($before as $old) {
            $pair = array_key_first(array_filter($unpaired, fn (DraftLine $new) => array_intersect(self::IDENTITY, $new->changedFields($old)) === []));
            if ($pair === null) {
                $missing[] = $old;
            } else {
                unset($unpaired[$pair]);
            }
        }

        return $missing === [] ? '' : sprintf($said, implode('; ', array_map(self::spoken(...), $missing)));
    }

    private static function spoken(DraftLine $line): string
    {
        return sprintf('%s, %s %s × %s', $line->name, (new Quantity((float) $line->quantity))->decimal(), $line->unit->label(), SpokenAmount::of($line->unitPrice));
    }
}
