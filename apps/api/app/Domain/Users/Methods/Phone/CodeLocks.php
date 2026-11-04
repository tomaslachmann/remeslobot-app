<?php

namespace App\Domain\Users\Methods\Phone;

use App\Domain\Users\SignIn\SignInRejected;
use App\Support\Time\DatabaseTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Zámky špatných kódů podle klíčů ({@see LockKey}). Špatné pokusy se počítají v okně klíče
 * od prvního špatného pokusu; zámek počítání nevynuluje, takže po jeho skončení zamkne klíč
 * znovu každý další špatný pokus v témže okně. Klíče jsou HMAC otisky; řádky se zamykají
 * `FOR UPDATE` vždy ve stejném pořadí, takže souběžné pokusy se počítají všechny.
 */
final class CodeLocks
{
    /**
     * Zamkne řádky klíčů pro zápis (chybějící založí).
     *
     * @param  list<LockKey>  $keys
     * @return list<array{LockKey, stdClass}>
     */
    public function acquire(array $keys): array
    {
        usort($keys, fn (LockKey $a, LockKey $b) => strcmp($a->hash, $b->hash));
        $locks = [];
        foreach ($keys as $key) {
            DB::table('sign_in_locks')->insertOrIgnore(['id' => (string) Str::uuid7(), 'key_hash' => $key->hash, 'created_at' => now(), 'updated_at' => now()]);
            $row = DB::table('sign_in_locks')->where('key_hash', $key->hash)->lockForUpdate()->first();
            $locks[] = [$key, $row instanceof stdClass ? $row : throw new LogicException('Zámek kódu chybí.')];
        }

        return $locks;
    }

    /**
     * @param  list<array{LockKey, stdClass}>  $locks
     *
     * @throws SignInRejected některý klíč je zamčený
     */
    public function assertUnlocked(array $locks): void
    {
        foreach ($locks as [, $row]) {
            $until = DatabaseTime::parse($row->locked_until);
            if ($until !== null && ($wait = DatabaseTime::secondsUntil($until)) > 0) {
                throw SignInRejected::locked($wait);
            }
        }
    }

    /**
     * Započítá špatný pokus do všech klíčů. Vrátí odmítnutí (`locked`, když se některý klíč
     * zamkl) a jestli se zamkl klíč, který zneplatní poslaný kód.
     *
     * @param  list<array{LockKey, stdClass}>  $locks
     * @return array{SignInRejected, bool}
     */
    public function fail(array $locks): array
    {
        $lockedFor = null;
        $invalidateCode = false;
        $now = now()->toImmutable();
        foreach ($locks as [$key, $row]) {
            $start = DatabaseTime::parse($row->window_start);
            $fresh = $start === null || $start->lte($now->subSeconds($key->windowSeconds));
            $failed = ($fresh || ! is_numeric($row->failed_attempts) ? 0 : (int) $row->failed_attempts) + 1;
            $reached = $failed >= $key->attempts;
            DB::table('sign_in_locks')->where('id', $row->id)->update([
                'failed_attempts' => $failed,
                'window_start' => $fresh ? $now : $start,
                'locked_until' => $reached ? $now->addSeconds($key->lockSeconds) : null,
                'updated_at' => $now,
            ]);
            if ($reached) {
                $lockedFor = max($lockedFor ?? 0, $key->lockSeconds);
                $invalidateCode = $invalidateCode || $key->invalidatesCode;
            }
        }

        return [$lockedFor === null ? SignInRejected::invalidCode() : SignInRejected::locked($lockedFor), $invalidateCode];
    }

    /**
     * Po úspěchu vynuluje klíče, které to mají v politice (adresa, zařízení).
     *
     * @param  list<array{LockKey, stdClass}>  $locks
     */
    public function clear(array $locks): void
    {
        $ids = [];
        foreach ($locks as [$key, $row]) {
            if ($key->resetOnSuccess) {
                $ids[] = $row->id;
            }
        }
        DB::table('sign_in_locks')->whereIn('id', $ids)->delete();
    }
}
