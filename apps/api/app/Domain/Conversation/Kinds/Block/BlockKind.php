<?php

namespace App\Domain\Conversation\Kinds\Block;

use App\Domain\Actions\PayloadFields;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\BlockTypes;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Conversation\Kinds\EntryView;

/**
 * Blok parťáka v rozhovoru (CONTEXT: Blok): `{"type": …, "slots": {…}}` ({@see Block}). Druh
 * bloku (den, volno, návštěvy…) je modul v registru ({@see BlockTypes}) a sloty ověří jeho
 * schéma; tady se podle druhu nevětví. Poslední blok tahu bez závěrečného textu nese i přemýšlení
 * (`thinking`, #760), doplněné po konci tahu.
 */
final readonly class BlockKind implements EntryKind
{
    public const string NAME = 'block';

    public function __construct(private BlockTypes $types) {}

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
        $content->assertRefs([]);
        PayloadFields::only($content->body, ['type', 'slots'], [EntryThinking::FIELD], EntryContent::INVALID);
        $this->types->validate(
            PayloadFields::text($content->body, 'type', EntryContent::INVALID),
            PayloadFields::object($content->body, 'slots', EntryContent::INVALID),
        );

        if (array_key_exists(EntryThinking::FIELD, $content->body)) {
            EntryThinking::validate($content->body);
        }
    }

    public function view(ConversationEntry $entry): EntryView
    {
        $type = $entry->body['type'] ?? null;
        /** @var array<string, mixed>|null $slots ověřené při zápisu */
        $slots = $entry->body['slots'] ?? null;

        return is_string($type) ? new EntryView(block: new Block($type, is_array($slots) ? $slots : []), thinking: EntryThinking::stored($entry->body)) : new EntryView;
    }
}
