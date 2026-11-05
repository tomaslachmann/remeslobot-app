<?php

namespace App\Support\Locks;

use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Zámek ve sdílené databázové cache (`cache.lock_store`), ne ve výchozí podle `CACHE_STORE`:
 * s `array`, `file` nebo lokálním Redisem by dva procesy API či workery vzaly tentýž zámek zároveň.
 * Používá ho zámek subjektu tahu i zámek diktátu.
 */
final class SharedLocks
{
    /** Zámek `$key`, který vyprší po `$seconds` sekundách, aby po pádu procesu nezůstal viset. */
    public static function lock(string $key, int $seconds): Lock
    {
        $store = Cache::store(config()->string('cache.lock_store'))->getStore();

        return $store instanceof LockProvider
            ? $store->lock($key, $seconds)
            : throw new LogicException('Úložiště zámků (cache.lock_store) zámky neumí.');
    }
}
