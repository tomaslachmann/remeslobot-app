<?php

namespace App\Domain\Conversation\Kinds\ProposalRef;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\AsideGroup;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryView;

/**
 * Návrh v rozhovoru (CONTEXT: Návrh): odkaz `proposal_id`, prázdný obsah. Stav a obsah návrhu
 * se čtou z návrhu, záznam je jen jeho místo v rozhovoru. Věta to není, je stranou řeči ({@see Aside}, #1991).
 */
final readonly class ProposalRefKind implements Aside
{
    public const string NAME = 'proposal_ref';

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
        PayloadFields::only($content->body, [], [], EntryContent::INVALID);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView;
    }
}
