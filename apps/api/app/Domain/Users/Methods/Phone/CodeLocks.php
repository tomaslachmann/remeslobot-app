<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\SignInSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Zámky špatných kódů (rozhodnutí zakladatele v #13): `sign_in.lock.attempts` špatných kódů
 * zamkne číslo pro danou adresu a pro dané zařízení, takže útočník zamkne číslo jen sobě.
 * Pojistka na samotné číslo (`sign_in.lock.phone_attempts` za `phone_window_seconds` ze všech
 * adres) ho pak zamkne pro všechny. Klíče jsou HMAC otisky; řádky se zamykají `FOR UPDATE`
 * vždy ve stejném pořadí, takže souběžné pokusy se počítají všechny.
 */
final class CodeLocks
{
    /** Klíč pojistky na celé číslo (zámek pro všechny). */
    public const string PHONE = 'phone';

    /**
     * Zamkne řádky klíčů pro zápis (chybějící založí) a vrátí je podle klíče.
     *
     * @param  array<string, string>  $keys  druh klíče => otisk
     * @return array<string, stdClass>
     */
    public function acquire(array $keys): array
    {
        $byHash = array_flip($keys);
        ksort($byHash);
        $rows = [];
        foreach ($byHash as $hash => $kind) {
            DB::table('sign_in_locks')->insertOrIgnore(['id' => (string) Str::uuid7(), 'key_hash' => $hash, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('sign_in_locks')->where('key_hash', $hash)->lockForUpdate()->first();
            $rows[$kind] = $row instanceof stdClass ? $row : throw new \LogicException('Zámek kódu chybí.');
        }

        return $rows;
    }

    /**
     * @param  array<string, stdClass>  $rows
     *
     * @throws SignInRejected některý klíč je zamčený
     */
    public function assertUnlocked(array $rows): void
    {
        foreach ($rows as $row) {
            $until = self::time($row->locked_until);
            if ($until !== null && ($wait = (int) ceil(now()->diffInSeconds($until, false))) > 0) {
                throw SignInRejected::locked($wait);
            }
        }
    }

    /**
     * Započítá špatný pokus do všech klíčů. Vrátí odmítnutí (`locked`, když se některý klíč
     * právě zamkl) a jestli se zamkla pojistka na celé číslo.
     *
     * @param  array<string, stdClass>  $rows
     * @return array{SignInRejected, bool}
     */
    public function fail(array $rows): array
    {
        $locked = false;
        $phoneLocked = false;
        foreach ($rows as $kind => $row) {
            $global = $kind === self::PHONE;
            [$limit, $window] = $global
                ? [SignInSettings::positive('lock.phone_attempts'), SignInSettings::positive('lock.phone_window_seconds')]
                : [SignInSettings::positive('lock.attempts'), null];
            $start = self::time($row->window_start);
            $fresh = self::time($row->locked_until) !== null || ($window !== null && ($start === null || $start->lt(now()->subSeconds($window))));
            $failed = ($fresh || ! is_numeric($row->failed_attempts) ? 0 : (int) $row->failed_attempts) + 1;
            $reached = $failed >= $limit;
            DB::table('sign_in_locks')->where('id', $row->id)->update([
                'failed_attempts' => $reached ? 0 : $failed,
                'window_start' => $fresh || $start === null ? now() : $start,
                'locked_until' => $reached ? now()->addSeconds(SignInSettings::positive('lock.seconds')) : null,
                'updated_at' => now(),
            ]);
            $locked = $locked || $reached;
            $phoneLocked = $phoneLocked || ($global && $reached);
        }

        return [$locked ? SignInRejected::locked(SignInSettings::positive('lock.seconds')) : SignInRejected::invalidCode(), $phoneLocked];
    }

    /**
     * Po úspěchu se počítání pro adresu a zařízení vynuluje; pojistka na číslo běží dál.
     *
     * @param  array<string, stdClass>  $rows
     */
    public function clear(array $rows): void
    {
        $ids = [];
        foreach ($rows as $kind => $row) {
            if ($kind !== self::PHONE) {
                $ids[] = $row->id;
            }
        }
        DB::table('sign_in_locks')->whereIn('id', $ids)->delete();
    }

    private static function time(mixed $value): ?Carbon
    {
        return is_string($value) ? Carbon::parse($value) : null;
    }
}
