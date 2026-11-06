<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Rejection;
use App\Support\Database\NulInJsonb;

/**
 * Příchozí zprávu nejde přijmout podle vstupu. V akci z ní `Actions::run` udělá odmítnutí,
 * {@see Inbox} ji vrátí v {@see ReceivedMessage}. Obsah zprávy ani identifikátory v ní nejsou.
 */
final class MessageRejected extends Rejection
{
    public const string UNKNOWN_CHANNEL = 'unknown_channel';

    public const string MISSING_PROVIDER_MESSAGE_ID = 'missing_provider_message_id';

    public const string PROVIDER_MESSAGE_CONFLICT = 'provider_message_conflict';

    public const string UNKNOWN_PERSON = 'unknown_person';

    public const string ASSISTANT_AUTHOR = 'assistant_author';

    public static function unknownChannel(string $channel): self
    {
        return new self(self::UNKNOWN_CHANNEL, "Neznámý kanál {$channel}.", ['channel' => $channel]);
    }

    public static function missingProviderMessageId(): self
    {
        return new self(self::MISSING_PROVIDER_MESSAGE_ID, 'Příchozí zpráva potřebuje poskytovatele a jeho ID zprávy.');
    }

    /** Stejné ID zprávy poskytovatele už má jiná zpráva (jiný odesílatel, místnost nebo obsah). */
    public static function providerMessageConflict(): self
    {
        return new self(self::PROVIDER_MESSAGE_CONFLICT, 'ID zprávy poskytovatele už patří jiné zprávě.');
    }

    public static function nulInInput(): self
    {
        return new self(NulInJsonb::CODE, NulInJsonb::REASON);
    }

    public static function assistantAuthor(): self
    {
        return new self(self::ASSISTANT_AUTHOR, 'Příchozí zprávu nepíše parťák: autor je zákazník, nebo řemeslník, který ji vložil.');
    }

    /**
     * @param  string  $field  `sender_person_id`, nebo `room_person_id`
     */
    public static function unknownPerson(string $field): self
    {
        return new self(self::UNKNOWN_PERSON, "Člověk z {$field} ve firmě není.", ['field' => $field]);
    }
}
