<?php

namespace App\Domain\Rooms\Channels\Storefront\Authors\Assistant;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Storefront\Authors\StorefrontAuthor;
use App\Domain\Rooms\RoomMessage;

/** Zprávu složil parťák: podepíše ji jménem persony firmy (že je AI, říká klient výlohy a pevná hranice). */
final readonly class AssistantAuthor implements StorefrontAuthor
{
    public function __construct(private AssistantPersonas $personas) {}

    public function name(): string
    {
        return AuthorKind::Assistant->value;
    }

    public function displayName(RoomMessage $message): string
    {
        return $this->personas->of($message->company_id)->name;
    }
}
