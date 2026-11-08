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
    /** @throws Rejection */
    public static function validate(EntryContent $content): void
    {
        $content->assertRefs([]);
        self::validateBody($content);
    }

    /**
     * Jen tvar obsahu; odkazy ověří modul druhu.
     *
     * @throws Rejection
     */
    public static function validateBody(EntryContent $content): void
    {
        PayloadFields::only($content->body, ['text'], [], EntryContent::INVALID);
        PayloadFields::text($content->body, 'text', EntryContent::INVALID);
    }

    public static function view(ConversationEntry $entry): EntryView
    {
        $text = $entry->body['text'] ?? null;

        return new EntryView(text: is_string($text) ? $text : null);
    }
}
