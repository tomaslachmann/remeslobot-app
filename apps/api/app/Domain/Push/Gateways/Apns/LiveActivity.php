<?php

namespace App\Domain\Push\Gateways\Apns;

use App\Domain\Push\NextStop\NextStop;
use App\Domain\Push\PushResult;
use App\Domain\Users\Actions\RegisterDevice;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Život živé aktivity s další zastávkou na iPhonu (#495): spuštění ze serveru, změna, ukončení a obnova. iOS nechá
 * aktivitu běžet nejvýš 8 hodin a po nich už ji server spolehlivě neukončí, proto se obnovuje s rezervou předem
 * (ověřit na telefonu: TODO(#327)). Aktivitu smí spustit i aplikace sama; server ji pak jen mění. Když ji uživatel
 * zavře, ten den se nevrátí (rozhodnutí zakladatele 22. 12. 2026, stejně jako Android v #328). Server se to dozví dvěma
 * cestami: APNs odmítne token aktivity (410), nebo aplikace ohlásí token `null` ({@see RegisterDevice}). TODO(#327):
 * aplikace pošle `null`, jen když žádná aktivita neběží (konec staré při obnově nehlásí, jinak by odpojila novou), a po
 * instalaci `null` zároveň s novým push tokenem.
 *
 * @phpstan-import-type NextStopDevice from NextStop
 */
final readonly class LiveActivity
{
    public const int RENEW_AFTER_MINUTES = 7 * 60 + 45;

    /** Po téhle době iOS aktivitu ukončí sám: odmítnutý token pak už neznamená, že ji zavřel uživatel. */
    private const int LIMIT_MINUTES = 8 * 60;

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
        $expired = self::runsFor($device, self::RENEW_AFTER_MINUTES);

        // Aktivita, kterou nejde obnovit, se aspoň ukončí: změna by na ni za chvíli už nedošla a visel by neplatný termín.
        if ($startedAt !== null && ($stop === null || ($expired && $device['live_activity_start_token'] === null))) {
            return self::end($device, $send);
        }
        if ($stop === null) {
            return $device['next_stop_sent'] === null ? null : ['next_stop_sent' => null];
        }
        if ($startedAt === null && self::closedOnDayOf($stop, $device['live_activity_closed_at'])) {
            return null;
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
            PushResult::InvalidToken => self::stopped(closed: true),
            default => null,
        };
    }

    /**
     * Co plyne z tokenů, které poslala aplikace. Token = aktivita běží. `null` u běžící aktivity = uživatel ji zavřel;
     * když token nové aktivity teprve přijde, zavření zase zruší. `null` spolu s novým push tokenem = nově
     * nainstalovaná aplikace: na telefonu nic není a zastávka se smí hned spustit.
     *
     * @param  array{live_activity_token?: string|null, live_activity_start_token?: string|null}  $tokens  jen poslaná pole
     * @return array<string, string|null> sloupce zařízení k zápisu
     */
    public static function reported(array $tokens, bool $running, bool $reinstalled): array
    {
        if (! array_key_exists('live_activity_token', $tokens)) {
            return $tokens;
        }
        if ($tokens['live_activity_token'] !== null) {
            return [...$tokens, 'live_activity_closed_at' => null, ...($running ? [] : ['live_activity_started_at' => CarbonImmutable::now()->toIso8601String()])];
        }
        if ($reinstalled) {
            return [...$tokens, 'live_activity_started_at' => null, 'live_activity_closed_at' => null];
        }

        return $running ? [...$tokens, ...self::stopped(closed: true)] : $tokens;
    }

    /**
     * Zápis aktivity, která na telefonu už není.
     *
     * @param  bool  $closed  zavřel ji uživatel
     * @return array<string, string|null>
     */
    private static function stopped(bool $closed): array
    {
        return [
            'live_activity_token' => null, 'live_activity_started_at' => null, 'next_stop_sent' => null,
            ...($closed ? ['live_activity_closed_at' => CarbonImmutable::now()->toIso8601String()] : []),
        ];
    }

    /** @param  NextStopDevice  $device */
    private static function runsFor(array $device, int $minutes): bool
    {
        $startedAt = $device['live_activity_started_at'];

        return $startedAt !== null && CarbonImmutable::parse($startedAt)->addMinutes($minutes) <= CarbonImmutable::now();
    }

    /** Zavřel uživatel aktivitu v den zastávky (v pásmu firmy)? */
    private static function closedOnDayOf(NextStop $stop, ?string $closedAt): bool
    {
        $start = CarbonImmutable::parse($stop->startsAt);

        return $closedAt !== null && CarbonImmutable::parse($closedAt)->setTimezone($start->getTimezone())->isSameDay($start);
    }

    /**
     * @param  NextStopDevice  $device
     * @param  Closure(string, string, ?NextStop): PushResult  $send
     * @return array<string, string|null>|null `null` = ukončit se nepodařilo
     */
    private static function end(array $device, Closure $send): ?array
    {
        $token = $device['live_activity_token'];

        return match ($token === null ? PushResult::Sent : $send($token, 'end', null)) {
            PushResult::Sent => self::stopped(closed: false),
            PushResult::InvalidToken => self::stopped(closed: ! self::runsFor($device, self::LIMIT_MINUTES)),
            default => null,
        };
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
        // Obnova: dokud se stará aktivita neukončí, nová by byla vedle ní a stará by ukazovala neplatný termín. Po
        // 8 hodinách ji iOS ukončí sám, takže se dál nečeká.
        $ended = null;
        if ($device['live_activity_started_at'] !== null) {
            $ended = self::end($device, $send);
            if (isset($ended['live_activity_closed_at']) || ($ended === null && ! self::runsFor($device, self::LIMIT_MINUTES))) {
                return $ended;
            }
        }
        $result = $send($startToken, 'start', $stop);
        if ($result === PushResult::Failed) {
            Cache::put($failed, true, CarbonImmutable::now()->addMinutes(self::START_RETRY_MINUTES));
        }

        return match ($result) {
            PushResult::Sent => ['live_activity_token' => null, 'live_activity_started_at' => CarbonImmutable::now()->toIso8601String(), 'next_stop_sent' => $stop->key()],
            PushResult::InvalidToken => [...($ended ?? []), 'live_activity_start_token' => null],
            default => $ended,
        };
    }
}
