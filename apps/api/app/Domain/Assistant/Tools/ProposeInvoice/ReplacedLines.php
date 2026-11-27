<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Quantity\Quantity;

/**
 * Položky, které čekající koncept měl a nový úplný seznam z `propose_invoice` nemá (review #1658 S1, rozhodnutí
 * orchestrátora: vzor `REPLACED` u dobropisu). Bára mezi zprávami nevidí dřívější výsledky (#1492), takže z věty
 * „přidej ještě…“ může poslat jen novou položku; výčet jí řekne, co z konceptu zmizelo, aby to řemeslníkovi řekla
 * nebo poslala seznam znovu celý. Položka zůstala, když nový seznam má položku se stejným názvem a stejnou položkou
 * ceníku ({@see DraftLine::changedFields()}); jiná cena nebo množství je úprava, ne zmizení. Údaje jsou z konceptu,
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
     */
    public static function sentence(array $before, array $after): string
    {
        $missing = array_filter($before, fn (DraftLine $old) => array_filter($after, fn (DraftLine $new) => array_intersect(self::IDENTITY, $new->changedFields($old)) === []) === []);

        return $missing === [] ? '' : sprintf(self::SAID, implode('; ', array_map(self::spoken(...), $missing)));
    }

    private static function spoken(DraftLine $line): string
    {
        return sprintf('%s, %s %s × %s', $line->name, (new Quantity((float) $line->quantity))->decimal(), $line->unit->label(), SpokenAmount::of($line->unitPrice));
    }
}
