<?php

namespace App\Domain\Rooms\Internal;

use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\MessageRejected;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;

/**
 * Kontroly příchozí zprávy společné pro `Inbox` (čtení před zápisem) a akci `ReceiveMessage`
 * (pojistka pod zámkem). Volá se v `CompanyContext::run()` firmy zprávy.
 */
final class InboundChecks
{
    /**
     * @throws MessageRejected neznámý kanál
     */
    public static function channel(string $name): Channel
    {
        return app(Channels::class)->find($name) ?? throw MessageRejected::unknownChannel($name);
    }

    /**
     * @throws MessageRejected chybí poskytovatel nebo jeho ID zprávy
     */
    public static function providerMessageId(string $provider, string $providerMessageId): void
    {
        if (trim($provider) === '' || trim($providerMessageId) === '') {
            throw MessageRejected::missingProviderMessageId();
        }
    }

    /**
     * Příchozí zprávu píše zvenku zákazník, nebo ji do místnosti vložil řemeslník (sdílení);
     * parťák příchozí zprávu nepíše.
     *
     * @throws MessageRejected autor `assistant`
     */
    public static function authorKind(AuthorKind $kind): void
    {
        if ($kind === AuthorKind::Assistant) {
            throw MessageRejected::assistantAuthor();
        }
    }

    /**
     * Už uložená táž zpráva, nebo `null`.
     *
     * @throws MessageRejected stejné ID poskytovatele má jiná zpráva
     */
    public static function stored(string $provider, string $providerMessageId, InboundIdentity $expected): ?RoomMessage
    {
        $stored = RoomMessage::query()
            ->where('provider', $provider)
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if ($stored === null) {
            return null;
        }

        return $expected->matches($stored, Room::query()->findOrFail($stored->origin_room_id ?? $stored->room_id)) ? $stored : throw MessageRejected::providerMessageConflict();
    }
}
