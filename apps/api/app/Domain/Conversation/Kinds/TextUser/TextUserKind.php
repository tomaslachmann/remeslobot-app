<?php

namespace App\Domain\Conversation\Kinds\TextUser;

use App\Domain\Actions\Rejection;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\EntryFacts;
use App\Domain\Conversation\Kinds\EntryView;
use App\Domain\Conversation\Kinds\TextBody;
use Illuminate\Support\Str;

/**
 * Zpráva řemeslníka parťákovi: `{"text": …}`. Píše ji jen řemeslník sám do svého rozhovoru. Když
 * je odpovědí na otázku parťáka, nese odkaz `proposal_id` na tu otázku (#703); jinak bez odkazů.
 *
 * Diktát z místnosti zákazníka (#1212) nese navíc `room_id`: místnost, o jejíhož zákazníka řemeslník mluví.
 * Je to strukturovaná identita, kterou parťák dostane vedle textu (zákazník nemusí mít jméno); aplikace
 * ji v pohledu záznamu nemá, protože ji poslala sama.
 */
final readonly class TextUserKind implements EntryFacts
{
    public const string NAME = 'text_user';

    /** Pole obsahu s místností, ze které řemeslník diktuje. */
    public const string ROOM = 'room_id';

    public function name(): string
    {
        return self::NAME;
    }

    public function author(): EntryAuthor
    {
        return EntryAuthor::Tradesman;
    }

    public function validate(EntryContent $content): void
    {
        $content->assertRefs($content->proposalId === null ? [] : ['proposal']);
        TextBody::validateBody($content, [self::ROOM]);
        $room = $content->body[self::ROOM] ?? null;
        if (array_key_exists(self::ROOM, $content->body) && (! is_string($room) || ! Str::isUuid($room))) {
            throw new Rejection(EntryContent::INVALID, 'Pole room_id musí být ID místnosti.');
        }
    }

    /** Místnost diktátu je data pro model, ne pokyn. */
    public function facts(array $entries): array
    {
        $facts = [];
        foreach ($entries as $entry) {
            $room = $entry->body[self::ROOM] ?? null;
            if (is_string($room)) {
                $facts[$entry->id] = [self::ROOM => $room];
            }
        }

        return $facts;
    }

    public function view(ConversationEntry $entry): EntryView
    {
        return TextBody::view($entry);
    }
}
