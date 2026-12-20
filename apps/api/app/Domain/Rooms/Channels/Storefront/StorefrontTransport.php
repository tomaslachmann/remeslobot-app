<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;

/**
 * Odeslání do výlohy: zákazník zprávu vidí v místnosti své relace (živý chat), žádný
 * poskytovatel ji nepředává, takže je odeslaná hned a dohledávat není co.
 */
final readonly class StorefrontTransport implements Transport
{
    public function name(): string
    {
        return 'storefront';
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::sent();
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::sent();
    }

    public function address(Recipient $recipient): ?string
    {
        return null;
    }

    /**
     * Zákazník do místnosti psal z výlohy, takže v ní má rozhovor své relace. Moje rozhodnutí
     * (implementace #180): rozhovor ve výloze se pozná podle příchozí zprávy z výlohy.
     * TODO(#669): kdy výloha doručí, rozhodne relace zákazníka v cookie; teď jedna dávná zpráva
     * z výlohy znamená „doručitelné“ navždy.
     */
    public function reaches(Recipient $recipient): bool
    {
        return $recipient->roomId !== null && CompanyContext::run($recipient->companyId, fn () => RoomMessage::query()
            ->where('room_id', $recipient->roomId)
            ->where('direction', MessageDirection::Inbound)
            ->where('channel', $this->name())
            ->exists());
    }
}
