<?php

namespace App\Domain\Push\Gateways\Apns;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushResult;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Život živé aktivity s další zastávkou na iPhonu (#495): spuštění ze serveru, změna, ukončení a obnova po 8 hodinách
 * (déle ji iOS běžet nenechá). Aktivitu smí spustit i aplikace sama; server ji pak jen mění. Když uživatel aktivitu
 * zavře, APNs její token odmítne a nová se spustí až po 8 hodinách od té zavřené.
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
final readonly class LiveActivity
{
    public const int RESTART_AFTER_HOURS = 8;

    /**
     * @param  NextStopDevice  $device
     * @param  Closure(string, string, ?NextStop): PushResult  $send  token, událost (`start`, `update`, `end`), zastávka
     * @return array<string, string|null>|null sloupce zařízení k zápisu; `null` = beze změny
     */
    public static function sync(array $device, ?NextStop $stop, Closure $send): ?array
    {
        $token = $device['live_activity_token'];
        $startedAt = $device['live_activity_started_at'];
        $expired = $startedAt !== null && CarbonImmutable::parse($startedAt)->addHours(self::RESTART_AFTER_HOURS) <= CarbonImmutable::now();

        if ($stop === null) {
            if ($startedAt === null) {
                return $device['next_stop_sent'] === null ? null : ['next_stop_sent' => null];
            }
            if ($token !== null && ! in_array($send($token, 'end', null), [PushResult::Sent, PushResult::InvalidToken], true)) {
                return null;
            }

            return ['live_activity_token' => null, 'live_activity_started_at' => null, 'next_stop_sent' => null];
        }

        if ($startedAt === null || $expired) {
            $startToken = $device['live_activity_start_token'];
            if ($startToken === null) {
                return null;
            }
            if ($token !== null) {
                $send($token, 'end', null);
            }

            return match ($send($startToken, 'start', $stop)) {
                PushResult::Sent => ['live_activity_token' => null, 'live_activity_started_at' => CarbonImmutable::now()->toIso8601String(), 'next_stop_sent' => $stop->key()],
                PushResult::InvalidToken => ['live_activity_start_token' => null],
                default => null,
            };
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
}
