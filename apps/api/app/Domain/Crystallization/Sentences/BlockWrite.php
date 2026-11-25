<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Actions\Action;
use App\Domain\Actions\Result;
use Closure;

/**
 * Jeden zápis z hotového bloku ({@see WritesBeforeProposals}): akce, klíč, který zápis v bloku rozliší
 * (řádek, nebo celý blok), a návrh, který z výsledku zápisu vznikne. Návrh dostane i výsledek odmítnutého
 * zápisu (třeba „už existuje“) a sám rozhodne, jestli z něj návrh je.
 */
final readonly class BlockWrite
{
    /**
     * @param  string  $key  rozlišení zápisu v bloku (`row_id` řádku, u zápisu z celého bloku stálé jméno)
     * @param  Closure(Result): ?BlockProposal  $proposal  návrh z výsledku zápisu (provedeného i odmítnutého), nebo žádný; běží ve firmě z kontextu
     */
    public function __construct(public string $key, public Action $action, public Closure $proposal) {}
}
