<?php

namespace App\Domain\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\People\Actions\ResolveSender;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\Rooms\Actions\ReceiveMessage;
use App\Domain\Rooms\Channels\Channel;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;

/**
 * Jediný vstup příchozích zpráv do místností (šev 1). Adaptér kanálu (výloha #23, SMS #37,
 * mail #38, telefon #45) zná firmu, které zpráva přišla, a předá zprávu, jak ji dostal.
 *
 * Postup, každý zápis je samostatný příkaz (agregát = jedna transakce, ADR 0038):
 * 1. Identifikátor odesílatele podle kanálu. Skryté nebo neplatné číslo nikoho nezaloží
 *    a zpráva dostane vlastní místnost bez člověka; neztratí se.
 * 2. Filtry odesílatelů ({@see SenderScreens}): číslo řemeslníka nebo soukromý kontakt
 *    se nespáruje a zpráva se do místnosti neuloží.
 * 3. `ResolveSender` (modul People): známý člověk, nebo nový zákazník.
 * 4. {@see ReceiveMessage}: zpráva v místnosti, jednou na zprávu poskytovatele.
 */
final readonly class Inbox
{
    public function __construct(
        private Actions $actions,
        private Channels $channels,
        private IdentifierTypes $identifierTypes,
        private SenderScreens $screens,
    ) {}

    public function receive(string $companyId, IncomingMessage $message): ReceivedMessage
    {
        $actor = Actor::system($companyId);
        $channel = $this->channels->get($message->channel);
        $sender = $message->senderPersonId;
        $identifier = $sender === null ? $this->identify($channel, $message->senderAddress) : null;

        if ($identifier !== null) {
            $excludedBy = CompanyContext::run($actor->companyId, fn () => $this->screens->excluding($identifier));

            if ($excludedBy !== null) {
                return ReceivedMessage::excluded($excludedBy);
            }

            $sender = self::string($this->succeed($actor, new ResolveSender($identifier->type, $identifier->value))->data['person_id']);
        }

        $stored = $this->succeed($actor, new ReceiveMessage(
            channel: $channel->name(),
            provider: $message->provider,
            providerMessageId: $message->providerMessageId,
            body: $message->body,
            authorPersonId: $sender,
            roomPersonId: $message->roomPersonId,
        ))->data;

        return ReceivedMessage::stored(
            self::string($stored['message_id']),
            self::string($stored['room_id']),
            is_string($stored['author_person_id']) ? $stored['author_person_id'] : null,
            $stored['duplicate'] === true,
        );
    }

    /**
     * Identifikátor odesílatele, nebo `null`, když ho kanál nemá, poskytovatel ho neposlal
     * nebo není platný (skryté číslo).
     */
    private function identify(Channel $channel, ?string $address): ?Identifier
    {
        $type = $channel->senderIdentifierType();

        if ($type === null || $address === null) {
            return null;
        }

        try {
            return $this->identifierTypes->identify($type, $address);
        } catch (InvalidIdentifier) {
            return null;
        }
    }

    private function succeed(Actor $actor, ReceiveMessage|ResolveSender $action): Result
    {
        $result = $this->actions->run($actor, $action);

        // Vstup je ověřený předem, takže odmítnutí tu je chyba, ne stav zprávy.
        return $result->ok() ? $result : throw new RuntimeException(sprintf('%s skončil %s: %s', $action::class, $result->outcome->value, $result->reason ?? ''));
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new RuntimeException('Příkaz nevrátil ID.');
    }
}
