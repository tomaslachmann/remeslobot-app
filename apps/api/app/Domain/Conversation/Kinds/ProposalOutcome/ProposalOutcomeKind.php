<?php

namespace App\Domain\Conversation\Kinds\ProposalOutcome;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\AsideGroup;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\NotAThing;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Proposals\CardConversation;

/**
 * Výsledek vyřízené karty jako záznam od systému (#802, ADR 0049 zásada 4, #1820): odkaz `proposal_id`. Jak
 * dopadla a co odešlo nebo proč ne, se čte z návrhu při čtení, takže text zákazníka se do rozhovoru nekopíruje.
 * Obsah nese jen {@see SystemInput::STARTS_TURN}, když výsledek spustí tah (o tom rozhoduje
 * {@see CardConversation::outcomeStartsTurn()}); jinak je prázdný a Bára o kartě ví v dalším tahu. Slova řemeslníka to nejsou. Aplikace ho neukazuje a není to místo karty: vyřízená
 * karta zůstane, kde byla, proto aplikace odkaz na návrh nedostane. Věta to není, je stranou řeči ({@see Aside}, #1991).
 */
final readonly class ProposalOutcomeKind implements Aside, NotAThing, SystemInput
{
    public const string NAME = 'proposal_outcome';

    public function group(): AsideGroup
    {
        return AsideGroup::Cards;
    }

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
        PayloadFields::only($content->body, [], [self::STARTS_TURN], EntryContent::INVALID);
        if (array_key_exists(self::STARTS_TURN, $content->body) && ! PayloadFields::flag($content->body, self::STARTS_TURN, EntryContent::INVALID)) {
            throw new Rejection(EntryContent::INVALID, 'Výsledek karty, který tah nespouští, pole '.self::STARTS_TURN.' nemá.');
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView(placesProposal: false);
    }
}
