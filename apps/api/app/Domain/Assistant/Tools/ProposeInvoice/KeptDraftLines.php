<?php

namespace App\Domain\Assistant\Tools\ProposeInvoice;

use App\Domain\Crystallization\References\Reference;
use App\Domain\Documents\Drafts\DraftLine;

/**
 * Řádky upravovaného konceptu s odkazem do ceníku, pro položku, která mezitím platit přestala (#524): řádek, který v
 * konceptu už je, drží své hodnoty. Každý řádek konceptu jde vzít jen jednou, takže další řádek na tutéž vyřazenou
 * položku je nový odkaz a neprojde. Mezi víc řádky téže položky rozhodne stejný název, pak stejná cena za jednotku.
 */
final class KeptDraftLines
{
    /** @var array<int, DraftLine> */
    private array $lines;

    /** @param  list<DraftLine>  $draft  položky konceptu před zápisem */
    public function __construct(array $draft)
    {
        $this->lines = array_filter($draft, fn (DraftLine $line) => $line->priceListItemId !== null);
    }

    /** Ještě nevzatý řádek konceptu s položkou ceníku `$reference`, nebo `null`. */
    public function take(Reference $reference, string $name, ?int $unitPrice): ?DraftLine
    {
        $found = null;
        $best = -1;
        foreach ($this->lines as $index => $line) {
            // Databáze má typ `uuid`, takže totéž ID ve velkých i malých písmenech je jedna položka.
            $score = ($line->name === $name ? 2 : 0) + ($line->unitPrice === $unitPrice ? 1 : 0);
            if (strcasecmp((string) $line->priceListItemId, $reference->id) === 0 && $score > $best) {
                [$found, $best] = [$index, $score];
            }
        }
        if ($found === null) {
            return null;
        }
        $line = $this->lines[$found];
        unset($this->lines[$found]);

        return $line;
    }
}
