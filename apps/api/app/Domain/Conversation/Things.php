<?php

namespace App\Domain\Conversation;

use App\Domain\Conversation\Kinds\EntryKinds;
use Illuminate\Database\Eloquent\Builder;

/**
 * Co se v rozhovoru počítá jako věc („středa · 9 věcí“, „Od včera se stalo 9 věcí“, #220): záznam
 * rozhovoru (CONTEXT: Záznam rozhovoru, „jedna věc v rozhovoru“), který nenapsal řemeslník sám,
 * tedy odpověď parťáka, blok, návrh nebo krok. Kdo záznam píše, říká modul druhu; jádro druhy
 * nezná. Jediné místo, kde se to pravidlo rozhoduje.
 */
final readonly class Things
{
    public function __construct(private EntryKinds $kinds) {}

    /** @param  Builder<ConversationEntry>  $entries */
    public function count(Builder $entries): int
    {
        $byKind = (clone $entries)->reorder()->groupBy('kind')->selectRaw('kind, count(*) as total')->toBase()->pluck('total', 'kind');
        $things = 0;

        foreach ($byKind as $kind => $total) {
            if ($this->kinds->stored((string) $kind)->author() !== EntryAuthor::Tradesman) {
                $things += is_numeric($total) ? (int) $total : 0;
            }
        }

        return $things;
    }
}
