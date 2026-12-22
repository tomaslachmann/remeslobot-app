<?php

namespace App\Domain\Push\NextStop;

use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Users\Actions\SignOutDevice;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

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

    public int $tries = 5;

    /** @var list<int> rozestupy pokusů v sekundách: dohromady přečkají asi 80 minut výpadku poskytovatele */
    public array $backoff = [60, 5 * 60, 15 * 60, 60 * 60];

    /** @param  NextStopDevice  $device */
    public function __construct(public string $platform, public array $device) {}

    public function handle(PushGateways $gateways): void
    {
        $gateway = $gateways->get($this->platform);
        $reachable = $this->device['push_token'] !== null || $this->device['live_activity_token'] !== null;
        if (! $reachable || ! $gateway->configured() || $gateway->nextStop($this->device, null) !== null) {
            return;
        }
        $delay = $this->backoff[$this->attempts() - 1] ?? null;
        if ($delay === null) {
            Log::warning('Další zastávku se z odhlášeného telefonu nepodařilo uklidit.', ['platform' => $this->platform]);

            return;
        }
        $this->release($delay);
    }
}
