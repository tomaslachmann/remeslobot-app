<?php

namespace App\Domain\Conversation\Kinds\TextAssistant;

use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\QuestionCards;
use App\Domain\Conversation\Kinds\TextBody;

/**
 * Odpověď parťáka řemeslníkovi: `{"text": …}`, celý text po streamu (režim `tradesman`, #219), s
 * přemýšlením `{"text": …, "thinking": {…}}`, když si Bára před odpovědí něco promýšlela (#705), a s rychlými odpovědmi
 * `{"text": …, "quick_replies": […]}`, když odpověď končí otázkou s možnostmi (#1816). Otázku položenou nástrojem nese
 * i jako fakt `question_cards` ({@see QuestionCards}).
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
        TextBody::validate($content, [EntryThinking::FIELD, QuickReplies::FIELD, QuestionCards::FIELD]);

        if (array_key_exists(EntryThinking::FIELD, $content->body)) {
            EntryThinking::validate($content->body);
        }
        if (array_key_exists(QuickReplies::FIELD, $content->body)) {
            QuickReplies::validate($content->body);
        }
        if (array_key_exists(QuestionCards::FIELD, $content->body)) {
            QuestionCards::validate($content->body);
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return new EntryView(text: TextBody::view($entry)->text, thinking: EntryThinking::stored($entry->body), quickReplies: QuickReplies::stored($entry->body));
    }
}
