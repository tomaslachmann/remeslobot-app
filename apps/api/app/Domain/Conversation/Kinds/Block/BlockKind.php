<?php

namespace App\Domain\Conversation\Kinds\Block;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Proposals\Types\PayloadFields;
use App\Support\Registry\Named;

/**
 * Blok parťáka v rozhovoru (CONTEXT: Blok): `{"type": …}` s druhem bloku (den, nabídka,
 * faktura…). TODO(#219): obsah bloku (sloty) a druhy bloků jako moduly přinese režim `tradesman`;
 * tady je jen druh, aby tabulka i kontrakt blok unesly.
 */
final readonly class BlockKind implements EntryKind
{
    public function name(): string
    {
        return 'block';
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Assistant;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs([]);
        PayloadFields::only($content->body, ['type'], [], EntryContent::INVALID);
        if (preg_match('/'.Named::PATTERN.'/', PayloadFields::text($content->body, 'type', EntryContent::INVALID)) !== 1) {
            throw new Rejection(EntryContent::INVALID, 'Druh bloku musí být stálé jméno ('.Named::PATTERN.').');
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        $type = $entry->body['type'] ?? null;

        return new EntryView(blockType: is_string($type) ? $type : null);
    }
}
