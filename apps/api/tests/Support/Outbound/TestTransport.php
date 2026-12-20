<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Transport;
use Closure;

/**
 * Odeslání e-mailu registrované jen v testu (skutečný e-mail přinese #38). Pamatuje si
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

    /**
     * Co se stane, zatímco poskytovatel zprávu přebírá (souběžný běh dispečera); vrácený kód
     * (`sent`, `failed`, `timeout`) platí místo `$send` jen pro tento pokus.
     *
     * @var (Closure(OutgoingMessage): ?string)|null
     */
    public static ?Closure $sending = null;

    /** Kód důvodu, se kterým poskytovatel zprávu při odeslání odmítne (`$send = 'failed'`). */
    public static string $failure = 'rejected_by_provider';

    /** Doručí testovací poskytovatel komukoli; `false` = člověku bez kontaktu nedoručí ani on (#1926). */
    public static bool $reaches = true;

    /** Adresa, kterou testovací poskytovatel ukáže řemeslníkovi na kartě; `null` = kanál adresu nemá. */
    public static ?string $address = null;

    public function __construct(private string $channel) {}

    public static function reset(): void
    {
        self::$sent = [];
        self::$lookedUp = [];
        self::$send = 'sent';
        self::$lookup = 'unknown';
        self::$failure = 'rejected_by_provider';
        self::$sending = null;
        self::$reaches = true;
        self::$address = null;
    }

    public function name(): string
    {
        return $this->channel;
    }

    public function send(OutgoingMessage $message): DispatchResult
    {
        self::$sent[] = $message;
        $outcome = self::$sending === null ? null : (self::$sending)($message);

        return match ($outcome ?? self::$send) {
            'timeout' => throw new \RuntimeException('Poskytovatel neodpověděl.'),
            'failed' => DispatchResult::failed(self::$failure),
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

    public function address(Recipient $recipient): ?string
    {
        return self::$address;
    }

    /** Testovací poskytovatel doručí vždy, dokud test neřekne jinak ({@see self::$reaches}). */
    public function reaches(Recipient $recipient): bool
    {
        return self::$reaches;
    }
}
