<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Support\Database\TransactionLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use RuntimeException;
use stdClass;

/**
 * Záznam každého příkazu poslaného do `Actions::run`, i odmítnutého (ADR 0038).
 *
 * Idempotence: úspěch i konflikt verze jsou konečné a se stejným klíčem se vrátí
 * znovu bez provedení (po konfliktu pošli příkaz s aktuální verzí a novým klíčem).
 * Odmítnutí pevnou hranicí, chybějícím podpisem nebo akcí (`Rejection`) konečné není: stejný příkaz
 * se stejným klíčem se po nápravě provede jako nový pokus a odmítnutí zůstane
 * v historii. Klíč nejde použít pro jiný příkaz.
 */
final class InvocationLog
{
    private static function table(Actor $actor): string
    {
        return $actor->companyId === null ? 'user_action_invocations' : 'action_invocations';
    }

    private static function ownerColumn(Actor $actor): string
    {
        return $actor->companyId === null ? 'user_id' : 'company_id';
    }

    private static function ownerId(Actor $actor): string
    {
        return $actor->companyId ?? $actor->id ?? throw new LogicException('Akce nemá vlastníka.');
    }

    private const string LOCK_SCOPE = 'idempotency';

    public static function start(Actor $actor, Action $action, ?string $idempotencyKey): string|Result
    {
        if ($idempotencyKey !== null && (new ReflectionClass($action))->isAnonymous()) {
            throw new LogicException('Akce s idempotenčním klíčem musí být pojmenovaná třída.');
        }

        $input = json_encode(get_object_vars($action), JSON_THROW_ON_ERROR);
        if ($actor->companyId !== null) {
            /** @var array<array-key, mixed> $decoded */
            $decoded = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
            AccountInputGuard::check($decoded);
        }

        if ($idempotencyKey !== null) {
            // Příkazy se stejným klíčem jdou za sebou až do commitu, takže každý vidí
            // výsledek předchozího a klíč nemůže souběžně připadnout jinému příkazu.
            TransactionLock::acquire(self::LOCK_SCOPE, $actor->ownerKey().':'.$idempotencyKey);

            if (($active = self::active($actor, $idempotencyKey)) !== null) {
                self::assertSameCommand($active, $actor, $action, $input);

                return self::resume($active);
            }

            // Klíč nejde použít pro jiný příkaz, ani po odmítnutí.
            if (($rejected = self::lastRejected($actor, $idempotencyKey)) !== null) {
                self::assertSameCommand($rejected, $actor, $action, $input);
            }
        }

        $id = (string) Str::uuid7();

        try {
            DB::transaction(fn () => DB::table(self::table($actor))->insert([
                'id' => $id,
                self::ownerColumn($actor) => self::ownerId($actor),
                'actor_kind' => $actor->kind->value,
                'actor_id' => $actor->id,
                'command_type' => $action::class,
                'input' => $input,
                'idempotency_key' => $idempotencyKey,
                'outcome' => Outcome::Pending->value,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException $e) {
            // Pojistka: zámek výše souběh se stejným klíčem řadí, sem by se nemělo dojít.
            $stored = $idempotencyKey !== null ? self::active($actor, $idempotencyKey) : null;

            if ($stored === null) {
                throw $e;
            }
            self::assertSameCommand($stored, $actor, $action, $input);

            return self::resume($stored);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function finish(Actor $actor, string $id, Outcome $outcome, array $data = [], ?string $reason = null): Result
    {
        $json = json_encode($data, JSON_THROW_ON_ERROR);

        $row = DB::selectOne(
            'update '.self::table($actor).' set outcome = ?, result = ?, reason = ?, updated_at = ? where id = ? and '.self::ownerColumn($actor)." = ? and outcome = 'pending' returning result",
            [$outcome->value, $json, $reason, now(), $id, self::ownerId($actor)],
        );

        if (! $row instanceof stdClass || ! is_string($row->result)) {
            throw new RuntimeException('Záznam příkazu nelze dokončit: chybí nebo už není rozpracovaný.');
        }
        /** @var array<string, mixed> $stored */
        $stored = json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);

        // Stejný tvar dat jako při pozdějším přehrání z databáze.
        return new Result($outcome, $id, $stored, $reason);
    }

    private static function assertSameCommand(stdClass $row, Actor $actor, Action $action, string $input): void
    {
        $sameCommand = $row->command_type === $action::class
            && $row->actor_kind === $actor->kind->value
            && strtolower(is_string($row->actor_id) ? $row->actor_id : '') === strtolower($actor->id ?? '')
            && DB::scalar('select ?::jsonb = ?::jsonb', [$row->input, $input]) === true;

        if (! $sameCommand) {
            throw new IdempotencyKeyConflict('Idempotenční klíč už patří jinému příkazu.');
        }
    }

    private static function resume(stdClass $row): Result
    {
        $outcome = Outcome::from(is_string($row->outcome) ? $row->outcome : '');

        if ($outcome === Outcome::Pending) {
            throw new IdempotencyKeyConflict('Příkaz se stejným klíčem se právě provádí.');
        }

        /** @var array<string, mixed> $data */
        $data = json_decode(is_string($row->result) ? $row->result : '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];

        return new Result(
            $outcome,
            is_string($row->id) ? $row->id : '',
            $data,
            is_string($row->reason) ? $row->reason : null,
            replayed: true,
        );
    }

    /**
     * Platný pokus s tímto klíčem (rozpracovaný, úspěšný nebo konflikt). Částečný
     * unikát zaručuje nejvýš jeden, takže nezáleží na pořadí podle času.
     */
    private static function active(Actor $actor, string $idempotencyKey): ?stdClass
    {
        $row = DB::table(self::table($actor))
            ->where(self::ownerColumn($actor), self::ownerId($actor))
            ->where('idempotency_key', $idempotencyKey)
            ->whereIn('outcome', [Outcome::Pending->value, Outcome::Ok->value, Outcome::Conflict->value])
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Poslední odmítnutý pokus s tímto klíčem; slouží jen ke kontrole, že jde o stejný příkaz.
     */
    private static function lastRejected(Actor $actor, string $idempotencyKey): ?stdClass
    {
        $row = DB::table(self::table($actor))
            ->where(self::ownerColumn($actor), self::ownerId($actor))
            ->where('idempotency_key', $idempotencyKey)
            ->whereIn('outcome', [Outcome::RejectedHardLimit->value, Outcome::RejectedSignature->value, Outcome::Rejected->value])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $row instanceof stdClass ? $row : null;
    }
}
