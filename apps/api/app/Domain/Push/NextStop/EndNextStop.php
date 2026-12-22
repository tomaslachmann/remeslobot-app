<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\Actions\SignOutDevice;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Uklidí další zastávku z telefonu, který se odhlásil ({@see SignOutDevice}), i na dálku: jméno a adresa zákazníka na
 * zamčené obrazovce nezůstanou. Zařízení už v databázi není, proto job nese jeho tokeny, ve frontě zašifrované.
 *
 * Živou aktivitu, jejíž token aplikace ještě neposlala, server ukončit neumí; při odhlášení v telefonu ji ukončí
 * aplikace sama (TODO(#327), notifikaci Androidu TODO(#328)).
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
final class EndNextStop implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int RETRY_SECONDS = 60;

    public int $tries = 5;

    /** @param  NextStopDevice  $device */
    public function __construct(public string $platform, public array $device) {}

    public function handle(PushGateways $gateways): void
    {
        if ($gateways->get($this->platform)->nextStop($this->device, null) === null && $this->attempts() < $this->tries) {
            $this->release(self::RETRY_SECONDS);
        }
    }
}
