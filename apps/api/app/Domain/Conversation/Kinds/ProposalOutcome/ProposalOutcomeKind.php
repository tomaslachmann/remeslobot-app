<?php

namespace App\Domain\Conversation\Kinds\ProposalOutcome;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\NotAThing;

/**
 * Karta z tahu nad místností, kterou řemeslník vyřídil (#802): odkaz `proposal_id`, prázdný obsah. Jak
 * dopadla a co odešlo, se čte z návrhu, takže text zákazníka se do rozhovoru nekopíruje. Píše ho systém
 * a sám tah nespouští: Bára o kartě ví v dalším tahu. Aplikace ho neukazuje a není to místo karty:
 * vyřízená karta zůstane, kde byla, proto aplikace odkaz na návrh nedostane.
 */
final readonly class ProposalOutcomeKind implements NotAThing
{
    public const string NAME = 'proposal_outcome';

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs(['proposal']);
        PayloadFields::only($content->body, [], [], EntryContent::INVALID);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView(placesProposal: false);
    }
}
