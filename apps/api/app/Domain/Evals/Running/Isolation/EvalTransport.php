<?php

namespace App\Domain\Evals\Running\Isolation;

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;

/**
 * Odeslání kanálu během eval sady ({@see Isolation}): nic nepošle a zprávu prohlásí za odeslanou
 * poskytovatelem `eval`. Zpráva tak projde celou cestou dispečera jako v produkci (převzetí
 * s oznámením AI, zápis výsledku) a skončí `sent`, ze kterého už nikdy neodejde.
 */
final readonly class EvalTransport implements Transport
{
    /** Poskytovatel, kterého eval zapíše k „odeslané“ zprávě. */
    public const string PROVIDER = 'eval';

    public function __construct(private string $channel) {}

    public function name(): string
    {
        return $this->channel;
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::sent(self::PROVIDER, $message->reference);
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        return DispatchResult::sent(self::PROVIDER, $message->reference);
    }

    public function address(Recipient $recipient): ?string
    {
        return null;
    }

    /** Eval nic nepošle, takže „doručí“ vždy. */
    public function reaches(Recipient $recipient): bool
    {
        return true;
    }
}
