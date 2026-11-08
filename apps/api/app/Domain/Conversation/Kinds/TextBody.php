<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;

/**
 * Obsah textového záznamu `{"text": …}`, společný textu řemeslníka i parťáka. Hlídá jen tvar,
 * textu nerozumí (ADR 0041).
 */
final class TextBody
{
    /**
     * @param  list<string>  $optional  další pole obsahu, která druh smí mít; jejich tvar hlídá druh
     *
     * @throws Rejection
     */
    public static function validate(EntryContent $content, array $optional = []): void
    {
        $content->assertRefs([]);
        self::validateBody($content, $optional);
    }

    /**
     * Jen tvar obsahu; odkazy ověří modul druhu.
     *
     * @param  list<string>  $optional
     *
     * @throws Rejection
     */
    public static function validateBody(EntryContent $content, array $optional = []): void
    {
        PayloadFields::only($content->body, ['text'], $optional, EntryContent::INVALID);
        PayloadFields::text($content->body, 'text', EntryContent::INVALID);
    }

    public static function view(ConversationEntry $entry): EntryView
    {
        $text = $entry->body['text'] ?? null;

        return new EntryView(text: is_string($text) ? $text : null);
    }
}
