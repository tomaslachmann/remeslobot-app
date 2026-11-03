<?php

namespace App\Domain\Rooms\Channels\Storefront;

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Transport;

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
}
