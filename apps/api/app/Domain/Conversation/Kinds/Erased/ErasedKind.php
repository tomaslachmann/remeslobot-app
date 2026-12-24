<?php

namespace App\Domain\Conversation\Kinds\Erased;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\NotAThing;
use App\Domain\Conversation\Kinds\OutsideHistory;

/**
 * Místo po záznamu, který smazal výmaz člověka (#1569, ADR 0040; zakladatel 24. 12. 2026: „Ano, smazat“): řádek
 * zůstává kvůli pořadí rozhovoru a kurzorům tahů, obsah ani odkazy na kartu a krok už nemá. Zapsat ho nejde, vzniká
 * jen z jiného záznamu při výmazu. Není to věc dne ({@see NotAThing}) a model ho nedostane v historii, ve shrnutí ani
 * vedle nich ({@see OutsideHistory} bez faktů): Bára o smazaném neví. Vstupem tahu není.
 *
 * TODO(#1569): aplikace záznam bez textu, bloku a karty přeskočí; místo „Smazáno“ v historii je mobilní díl.
 */
final readonly class ErasedKind implements NotAThing, OutsideHistory
{
    public const string NAME = 'erased';

    public function name(): string
    {
        return self::NAME;
    }

    /** Jako ostatní záznamy od systému: slova řemeslníka to nejsou a tah nespustí. */
    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        throw new Rejection(EntryContent::INVALID, 'Smazaný záznam nejde zapsat ani doplnit.');
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView(placesProposal: false);
    }

    public function facts(array $entries): array
    {
        return [];
    }
}
