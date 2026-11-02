<?php

namespace App\Domain\Actions\Internal;

use Illuminate\Support\Facades\DB;

/** Transakční značka vlastníka akce a jejího uživatelského aktéra. */
final class WriteGuard
{
    /** @var list<array{string, string}> */
    private static array $stack = [];

    public static function open(string $owner, ?string $actorId = null, ?string $idempotencyKey = null): void
    {
        if (self::$stack !== [] && self::$stack[array_key_last(self::$stack)][0] !== $owner) {
            throw new \LogicException('Akce různých vlastníků musí proběhnout odděleně.');
        }
        if (self::$stack !== [] && $idempotencyKey !== null) {
            throw new \LogicException('Vnořená akce nesmí mít idempotenční klíč.');
        }
        $entry = [$owner, $actorId === null ? '' : strtolower($actorId)];
        self::apply($entry);
        self::$stack[] = $entry;
    }

    public static function close(): void
    {
        array_pop(self::$stack);
        self::apply(self::$stack === [] ? ['', ''] : self::$stack[array_key_last(self::$stack)]);
    }

    /** Po SQL chybě hodnoty vrátí rollback, zde se srovná stav procesu. */
    public static function abandon(): void
    {
        array_pop(self::$stack);
    }

    /** @param array{string, string} $entry */
    private static function apply(array $entry): void
    {
        DB::select("select set_config('app.in_action', ?, true), set_config('app.action_actor_id', ?, true)", $entry);
    }
}
