<?php

namespace Tests\Support\Push;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushGateway;
use App\Domain\Push\PushMessage;
use App\Domain\Push\PushResult;
use Closure;

/** Falešná brána push pro testy: nic neodesílá, zapamatuje si zprávy a výsledek vrací podle tokenu. */
final class FakePushGateway implements PushGateway
{
    /** @var list<array{message: PushMessage, token: string}> */
    public array $sent = [];

    /** @var array<string, PushResult> */
    private array $results = [];

    /** Co se stane těsně před odesláním (třeba souběžná změna tokenu). */
    public ?Closure $beforeSend = null;

    public function __construct(private readonly string $platform) {}

    public function name(): string
    {
        return $this->platform;
    }

    public function answer(string $token, PushResult $result): void
    {
        $this->results[$token] = $result;
    }

    public function configured(): bool
    {
        return true;
    }

    public function nextStopNeedsNotifications(): bool
    {
        return false;
    }

    public function nextStop(array $device, ?NextStop $stop): ?array
    {
        return null;
    }

    public function send(PushMessage $message, string $token): PushResult
    {
        if ($this->beforeSend !== null) {
            ($this->beforeSend)($token);
        }
        $this->sent[] = ['message' => $message, 'token' => $token];

        return $this->results[$token] ?? PushResult::Sent;
    }
}
