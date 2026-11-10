<?php

namespace App\Domain\Conversation\Kinds\StepRef;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryView;

/**
 * Krok parťáka v rozhovoru (CONTEXT: Krok): odkaz `step_id`, prázdný obsah. Co parťák udělal,
 * se čte z deníku, záznam je jen jeho místo v rozhovoru.
 */
final readonly class StepRefKind implements EntryKind
{
    public const string NAME = 'step_ref';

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
        $content->assertRefs(['step']);
        PayloadFields::only($content->body, [], [], EntryContent::INVALID);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView;
    }
}
