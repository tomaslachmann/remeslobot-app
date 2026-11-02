<?php

namespace Tests\Support\Events;

use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use Closure;
use RuntimeException;

/**
 * Testovací konzument: zapamatuje si, co zpracoval, a umí selhat na zvolené hodnotě.
 */
final class RecordingConsumer implements Consumer
{
    /** @var list<array{company: string, seq: int, test: bool, value: mixed}> */
    public static array $processed = [];

    /** Na které hodnotě testovací události selže; `null` nikdy. */
    public static ?int $failOn = null;

    /** Účinek v transakci konzumenta před případným selháním. */
    public static ?Closure $effect = null;

    /** Odkud začne nový kurzor. */
    public static StartFrom $startsAt = StartFrom::Beginning;

    public static function reset(): void
    {
        self::$processed = [];
        self::$failOn = null;
        self::$effect = null;
        self::$startsAt = StartFrom::Beginning;
    }

    public function name(): string
    {
        return 'test.recording';
    }

    public function startsAt(): StartFrom
    {
        return self::$startsAt;
    }

    public function handle(StoredEvent $event): void
    {
        if (self::$effect !== null) {
            (self::$effect)($event);
        }
        if (self::$failOn !== null && ($event->payload['value'] ?? null) === self::$failOn) {
            throw new RuntimeException("Konzument selhal na hodnotě {$event->payload['value']}.");
        }

        self::$processed[] = ['company' => $event->companyId, 'seq' => $event->seq, 'test' => $event->is(TestEvent::class), 'value' => $event->payload['value'] ?? null];
    }
}
