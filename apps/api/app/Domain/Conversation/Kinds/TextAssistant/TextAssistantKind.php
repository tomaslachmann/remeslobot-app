<?php

namespace App\Domain\Conversation\Kinds\TextAssistant;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\TextBody;

/**
 * Odpověď parťáka řemeslníkovi: `{"text": …}`, celý text po streamu (režim `tradesman`, #219).
 */
final readonly class TextAssistantKind implements EntryKind
{
    public const string NAME = 'text_assistant';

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
        TextBody::validate($content);
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return TextBody::view($entry);
    }
}
