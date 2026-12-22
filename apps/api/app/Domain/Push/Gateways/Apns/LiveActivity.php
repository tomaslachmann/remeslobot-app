<?php

namespace App\Domain\Push\Gateways\Apns;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushResult;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Život živé aktivity s další zastávkou na iPhonu (#495): spuštění ze serveru, změna, ukončení a obnova. iOS nechá
 * aktivitu běžet nejvýš 8 hodin a po nich už ji server spolehlivě neukončí, proto se obnovuje s rezervou předem
 * (ověřit na telefonu: TODO(#327)). Aktivitu smí spustit i aplikace sama; server ji pak jen mění. Když ji uživatel
 * zavře (aplikace ohlásí `null`, nebo APNs token odmítne), nová se spustí až po stejné době od začátku té zavřené.
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
final readonly class LiveActivity
{
    public const int RENEW_AFTER_MINUTES = 7 * 60 + 45;

    /** Odstup po nezdařeném spuštění: po vypršení spojení mohla aktivita vzniknout a další by byla vedle ní. */
    private const int START_RETRY_MINUTES = 5;

    /**
     * @param  NextStopDevice  $device
     * @param  Closure(string, string, ?NextStop): PushResult  $send  token, událost (`start`, `update`, `end`), zastávka
     * @return array<string, string|null>|null sloupce zařízení k zápisu; `null` = beze změny
     */
    public static function sync(array $device, ?NextStop $stop, Closure $send): ?array
    {
        $token = $device['live_activity_token'];
        $startedAt = $device['live_activity_started_at'];
        $expired = $startedAt !== null && CarbonImmutable::parse($startedAt)->addMinutes(self::RENEW_AFTER_MINUTES) <= CarbonImmutable::now();

        // Aktivita, kterou nejde obnovit, se aspoň ukončí: změna by na ni za chvíli už nedošla a visel by neplatný termín.
        if ($startedAt !== null && ($stop === null || ($expired && $device['live_activity_start_token'] === null))) {
            return self::end($token, $send);
        }
        if ($stop === null) {
            return $device['next_stop_sent'] === null ? null : ['next_stop_sent' => null];
        }
        if ($startedAt === null || $expired) {
            return self::start($device, $stop, $send);
        }

        // Token běžící aktivity aplikace teprve pošle: změna počká.
        if ($token === null || $device['next_stop_sent'] === $stop->key()) {
            return null;
        }

        return match ($send($token, 'update', $stop)) {
            PushResult::Sent => ['next_stop_sent' => $stop->key()],
            PushResult::InvalidToken => ['live_activity_token' => null],
            default => null,
        };
    }

    /**
     * @param  Closure(string, string, ?NextStop): PushResult  $send
     * @return array<string, null>|null
     */
    private static function end(?string $token, Closure $send): ?array
    {
        if ($token !== null && ! in_array($send($token, 'end', null), [PushResult::Sent, PushResult::InvalidToken], true)) {
            return null;
        }

        return ['live_activity_token' => null, 'live_activity_started_at' => null, 'next_stop_sent' => null];
    }

    /**
     * @param  NextStopDevice  $device
     * @param  Closure(string, string, ?NextStop): PushResult  $send
     * @return array<string, string|null>|null
     */
    private static function start(array $device, NextStop $stop, Closure $send): ?array
    {
        $startToken = $device['live_activity_start_token'];
        $failed = 'push:live-activity-start-failed:'.hash('sha256', (string) $startToken);
        if ($startToken === null || Cache::has($failed)) {
            return null;
        }
        if ($device['live_activity_token'] !== null) {
            $send($device['live_activity_token'], 'end', null);
        }
        $result = $send($startToken, 'start', $stop);
        if ($result === PushResult::Failed) {
            Cache::put($failed, true, CarbonImmutable::now()->addMinutes(self::START_RETRY_MINUTES));
        }

        return match ($result) {
            PushResult::Sent => ['live_activity_token' => null, 'live_activity_started_at' => CarbonImmutable::now()->toIso8601String(), 'next_stop_sent' => $stop->key()],
            PushResult::InvalidToken => ['live_activity_start_token' => null],
            default => null,
        };
    }
}
