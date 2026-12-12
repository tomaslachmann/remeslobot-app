<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Documents\Drafts\DraftLine;
use App\Domain\Documents\Drafts\DraftLines;

/**
 * Které položky konceptu faktury zápis úplného seznamu z `propose_invoice` změnil a v jakých polích (review #1946 S1):
 * model posílá celý seznam, takže při úpravě jedné položky může opisem změnit i jinou (třeba cenu položky ceníku, když
 * pošle `unit_price` null a ceník má mezitím jinou cenu). Věta ty změny Báře řekne, aby je řekla řemeslníkovi a nečekaná
 * změna byla vidět. Změny počítá úprava konceptu ({@see DraftLines::changes()}), tady se jen řeknou; položky, které
 * z konceptu zmizely, říká {@see ReplacedLines}.
 */
final class ChangedLines
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Zápis změnil v konceptu tyto položky (číslo, název, změna a změněná pole): %s. Řekni řemeslníkovi, co se změnilo; když se změnilo i něco, o čem nemluvil, řekni mu to a zeptej se, jestli to tak má být.';

    /**
     * Věta o změněných a přidaných položkách, nebo prázdný text.
     *
     * @param  list<array{line: int, change: string, fields: list<string>}>  $changes  ({@see DraftLines::changes()})
     * @param  list<DraftLine>  $after  zapsaný úplný seznam
     */
    public static function sentence(array $changes, array $after): string
    {
        $said = [];
        foreach ($changes as $change) {
            $line = $after[$change['line'] - 1] ?? null;
            if ($line !== null) {
                $said[] = sprintf('%d „%s“ %s%s', $change['line'], $line->name, $change['change'], $change['fields'] === [] ? '' : ' ('.implode(', ', $change['fields']).')');
            }
        }

        return $said === [] ? '' : sprintf(self::SAID, implode('; ', $said));
    }
}
