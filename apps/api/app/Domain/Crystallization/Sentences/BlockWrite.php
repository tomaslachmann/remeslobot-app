<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Actions\Action;
use Closure;

/**
 * Jeden zápis z hotového bloku ({@see WritesBeforeProposals}): akce, klíč, který zápis v bloku rozliší
 * (řádek, nebo celý blok), a návrh, který z výsledku zápisu vznikne. Odmítnutý zápis návrh nemá.
 */
final readonly class BlockWrite
{
    /**
     * @param  string  $key  rozlišení zápisu v bloku (`row_id` řádku, u zápisu z celého bloku stálé jméno)
     * @param  Closure(array<string, mixed>): ?BlockProposal  $proposal  návrh z dat výsledku provedené akce, nebo žádný
     */
    public function __construct(public string $key, public Action $action, public Closure $proposal) {}
}
