<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Transport;

/**
 * Odeslání kanálu registrované jen v testu (skutečná SMS je #37, e-mail #38). Pamatuje si
 * odeslané a dohledávané pokusy; `$send` a `$lookup` říkají, jak poskytovatel odpoví
 * (`timeout` při odeslání = výjimka, jako když poskytovatel neodpoví).
 */
final class TestTransport implements Transport
{
    /** @var list<OutgoingMessage> */
    public static array $sent = [];

    /** @var list<OutgoingMessage> */
    public static array $lookedUp = [];

    public static string $send = 'sent';

    public static string $lookup = 'unknown';

    public function __construct(private string $channel) {}

    public static function reset(): void
    {
        self::$sent = [];
        self::$lookedUp = [];
        self::$send = 'sent';
        self::$lookup = 'unknown';
    }

    public function name(): string
    {
        return $this->channel;
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        self::$sent[] = $message;

        return match (self::$send) {
            'timeout' => throw new \RuntimeException('Poskytovatel neodpověděl.'),
            'failed' => DispatchResult::failed('rejected_by_provider'),
            default => DispatchResult::sent('test', $message->reference),
        };
    }

    public function lookup(OutgoingMessage $message): DispatchResult
    {
        self::$lookedUp[] = $message;

        return match (self::$lookup) {
            'sent' => DispatchResult::sent('test', $message->reference),
            'failed' => DispatchResult::failed('not_delivered'),
            default => DispatchResult::unknown(),
        };
    }
}
