<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use Illuminate\Support\Str;
use RuntimeException;

/** Příjem z výlohy a její simulace mají stejný způsob založení člověka pro relaci. */
final readonly class StorefrontMessages
{
    public function __construct(private Actions $actions, private Inbox $inbox) {}

    public function receive(string $companyId, string $session, string $text, string $provider = 'storefront'): ReceivedMessage
    {
        $actor = Actor::system($companyId);
        // Klíč akce je omezený na firmu. Souběžné zprávy jedné relace založí člověka jen jednou.
        // TODO(#669): vazba relace na člověka je jen přehrání tohoto idempotenčního klíče
        // v `action_invocations`. Rozbije ji výmaz člověka, retence záznamu příkazů (#296)
        // i změna veřejných vlastností `CreatePerson`; skutečná relace výlohy vznikne v #669.
        $key = self::key($session, $provider);
        $result = $this->actions->run($actor, new CreatePerson(roles: [PersonRole::Customer]), $key);
        $personId = $result->data['person_id'] ?? null;
        if (! $result->ok() || ! is_string($personId)) {
            throw new RuntimeException('Výloha nemohla založit člověka pro relaci.');
        }

        return $this->inbox->receive($companyId, new IncomingMessage(
            channel: 'storefront',
            provider: $provider,
            providerMessageId: (string) Str::uuid7(),
            body: $text,
            senderPersonId: $personId,
        ), $actor);
    }

    public function personId(string $companyId, string $session): ?string
    {
        $result = $this->actions->completed(Actor::system($companyId), CreatePerson::class, self::key($session, 'storefront'));
        $id = $result?->data['person_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    private static function key(string $session, string $provider): string
    {
        return "storefront:{$provider}:".hash('sha256', $session);
    }
}
