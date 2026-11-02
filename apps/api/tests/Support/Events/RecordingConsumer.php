<?php

namespace Tests\Support\Events;

use App\Domain\Events\Consumer;
use App\Domain\Events\StoredEvent;
use Closure;
use RuntimeException;

/**
 * Testovací konzument: zapamatuje si, co zpracoval, a umí selhat na zvolené hodnotě.
 */
final class RecordingConsumer implements Consumer
{
    /** @var list<array{company: string, seq: int, type: string, value: mixed}> */
    public static array $processed = [];

    /** Na které hodnotě testovací události selže; `null` nikdy. */
    public static ?int $failOn = null;

    /** Účinek v transakci konzumenta před případným selháním. */
    public static ?Closure $effect = null;

    public static function reset(): void
    {
        self::$processed = [];
        self::$failOn = null;
        self::$effect = null;
    }

    public function name(): string
    {
        return 'test.recording';
    }

    public function handle(StoredEvent $event): void
    {
        if (self::$effect !== null) {
            (self::$effect)($event);
        }
        if (self::$failOn !== null && ($event->payload['value'] ?? null) === self::$failOn) {
            throw new RuntimeException("Konzument selhal na hodnotě {$event->payload['value']}.");
        }

        self::$processed[] = ['company' => $event->companyId, 'seq' => $event->seq, 'type' => $event->type, 'value' => $event->payload['value'] ?? null];
    }
}
