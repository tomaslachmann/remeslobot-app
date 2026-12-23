<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Support\Database\Jsonb;
use App\Support\Database\TransactionLock;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use ReflectionClass;
use RuntimeException;
use stdClass;

/**
 * Záznam příkazů poslaných do `Actions::run`, včetně běžných odmítnutí (ADR 0038).
 *
 * Idempotence: úspěch i konflikt verze jsou konečné a se stejným klíčem se vrátí
 * znovu bez provedení (po konfliktu pošli příkaz s aktuální verzí a novým klíčem).
 * Odmítnutí pevnou hranicí, chybějícím podpisem nebo akcí (`Rejection`) konečné není: stejný příkaz
 * se stejným klíčem se po nápravě provede jako nový pokus a odmítnutí zůstane
 * v historii. Výjimka je „Píšu sám“ (#771, rozhodnutí zakladatele), které původní odmítnutí
 * přehraje přes {@see self::rejectedWith()}. Klíč nejde použít pro jiný příkaz.
 */
final class InvocationLog
{
    private const string LOCK_SCOPE = 'idempotency';

    public static function start(Actor $actor, Action $action, ?string $idempotencyKey): string|Result
    {
        $owner = Owner::of($actor);

        if ($idempotencyKey !== null && (new ReflectionClass($action))->isAnonymous()) {
            throw new LogicException('Akce s idempotenčním klíčem musí být pojmenovaná třída.');
        }

        $input = self::input($action);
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
            DB::transaction(fn () => DB::table($owner->invocationTable)->insert([
                'id' => $id,
                $owner->column => $owner->id,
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

    /** Vstup příkazu, jak se ukládá do záznamu a porovnává při opakování: veřejné vlastnosti akce jako JSON. */
    public static function input(Action $action): string
    {
        return Jsonb::encode(get_object_vars($action));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function finish(Actor $actor, string $id, Outcome $outcome, array $data = [], ?string $reason = null): Result
    {
        $owner = Owner::of($actor);

        $json = Jsonb::encode($data);

        $row = DB::selectOne(
            'update '.$owner->invocationTable.' set outcome = ?, result = ?, reason = ?, updated_at = ? where id = ? and '.$owner->column.' = ? and outcome = ? returning result',
            [$outcome->value, $json, $reason, now(), $id, $owner->id, Outcome::Pending->value],
        );

        if (! $row instanceof stdClass || ! is_string($row->result)) {
            throw new RuntimeException('Záznam příkazu nelze dokončit: chybí nebo už není rozpracovaný.');
        }
        /** @var array<string, mixed> $stored */
        $stored = json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);

        // Stejný tvar dat jako při pozdějším přehrání z databáze.
        return new Result($outcome, $id, $stored, $reason);
    }

    /**
     * Odmítnutí příkazu, jehož vlastník neexistuje (založení vlastníka): rozpracovaný záznam
     * smaže a výsledek vrátí bez zápisu.
     *
     * @param  array<string, mixed>  $data
     */
    public static function discard(Actor $actor, string $id, Outcome $outcome, array $data = [], ?string $reason = null): Result
    {
        $owner = Owner::of($actor);
        DB::table($owner->invocationTable)->where('id', $id)->where('outcome', Outcome::Pending->value)->delete();

        return new Result($outcome, $id, $data, $reason);
    }

    /** Konečný výsledek příkazu `$id` vlastníka aktéra, nebo `null`, když takový není nebo se ještě provádí. */
    public static function find(Actor $actor, string $id): ?Result
    {
        $owner = Owner::of($actor);
        $row = DB::table($owner->invocationTable)->where($owner->column, $owner->id)->where('id', $id)->where('outcome', '!=', Outcome::Pending->value)->first();

        return $row instanceof stdClass ? self::resume($row) : null;
    }

    /**
     * Úspěšný pokus příkazu typu `$type` od aktéra s tímto klíčem, nebo `null`; vstup neporovná
     * a zámek klíče nebere (proč a kdy smí, viz `Actions::completed`).
     *
     * @param  class-string<Action>  $type
     */
    public static function completed(Actor $actor, string $type, string $idempotencyKey): ?Result
    {
        $row = self::active($actor, $idempotencyKey);

        return $row !== null
            && $row->outcome === Outcome::Ok->value
            && self::sameTypeAndActor($row, $type, $actor)
            ? self::resume($row)
            : null;
    }

    /**
     * Konečný pokus (úspěch nebo konflikt verze), jehož vstup obsahuje `$input` (JSON obsažení),
     * nebo `null`, pokud neexistuje nebo ještě není hotový. Jiný typ, aktér nebo vstup je `IdempotencyKeyConflict`
     * jako při přehrání (viz `Actions::completedWith`).
     *
     * @param  class-string<Action>  $type
     * @param  array<string, mixed>  $input
     * @param  array<string, list<mixed>>  $oneOf  pole, kde stačí shoda s jednou z hodnot
     */
    public static function completedWith(Actor $actor, string $type, string $idempotencyKey, array $input, array $oneOf = []): ?Result
    {
        $json = Jsonb::encode((object) $input);
        $row = self::active($actor, $idempotencyKey);
        if ($row === null || ! in_array($row->outcome, [Outcome::Ok->value, Outcome::Conflict->value], true)) {
            return null;
        }

        return self::replay($row, $actor, $type, $json, $oneOf);
    }

    /**
     * Poslední odmítnutý pokus, jehož vstup obsahuje `$input`, nebo `null`, když žádný není. Jiný
     * typ, aktér nebo vstup je `IdempotencyKeyConflict` (viz `Actions::rejectedWith`).
     *
     * @param  class-string<Action>  $type
     * @param  array<string, mixed>  $input
     * @param  array<string, list<mixed>>  $oneOf  pole, kde stačí shoda s jednou z hodnot
     */
    public static function rejectedWith(Actor $actor, string $type, string $idempotencyKey, array $input, array $oneOf = []): ?Result
    {
        $json = Jsonb::encode((object) $input);
        $row = self::lastRejected($actor, $idempotencyKey);

        return $row === null ? null : self::replay($row, $actor, $type, $json, $oneOf);
    }

    /**
     * @param  class-string<Action>  $type
     * @param  array<string, list<mixed>>  $oneOf
     */
    private static function replay(stdClass $row, Actor $actor, string $type, string $json, array $oneOf): Result
    {
        $sameCommand = self::sameTypeAndActor($row, $type, $actor)
            && ($json === '{}' || DB::scalar('select ?::jsonb @> ?::jsonb', [$row->input, $json]) === true)
            && self::matchesOneOf($row, $oneOf);

        return $sameCommand ? self::resume($row) : throw new IdempotencyKeyConflict('Idempotenční klíč už patří jinému příkazu.');
    }

    /** @param array<string, list<mixed>> $oneOf */
    private static function matchesOneOf(stdClass $row, array $oneOf): bool
    {
        /** @var array<string, mixed> $stored */
        $stored = json_decode(is_string($row->input) ? $row->input : '{}', true, flags: JSON_THROW_ON_ERROR);

        return array_all($oneOf, fn (array $values, string $field) => in_array($stored[$field] ?? null, $values, true));
    }

    private static function assertSameCommand(stdClass $row, Actor $actor, Action $action, string $input): void
    {
        // Neprovedený příkaz k vymazanému má uložený vstup bez textu ({@see InvocationInput::forgetRefused()}).
        $refused = ! in_array($row->outcome, [Outcome::Ok->value, Outcome::Pending->value], true);
        $kept = $refused ? InvocationInput::afterRefusal($action, $input, self::resume($row)->data['code'] ?? null) : $input;
        if (! self::sameTypeAndActor($row, $action::class, $actor) || DB::scalar('select ?::jsonb in (?::jsonb, ?::jsonb)', [$row->input, $input, $kept]) !== true) {
            throw new IdempotencyKeyConflict('Idempotenční klíč už patří jinému příkazu.');
        }
    }

    /** @param class-string<Action> $type */
    private static function sameTypeAndActor(stdClass $row, string $type, Actor $actor): bool
    {
        return $row->command_type === $type
            && $row->actor_kind === $actor->kind->value
            && strtolower(is_string($row->actor_id) ? $row->actor_id : '') === strtolower($actor->id ?? '');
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
        $owner = Owner::of($actor);

        $row = DB::table($owner->invocationTable)
            ->where($owner->column, $owner->id)
            ->where('idempotency_key', $idempotencyKey)
            ->whereIn('outcome', [Outcome::Pending->value, Outcome::Ok->value, Outcome::Conflict->value])
            ->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Poslední odmítnutý pokus s tímto klíčem: ke kontrole, že jde o stejný příkaz, a k přehrání
     * odmítnutí tam, kde to volající chce ({@see self::rejectedWith()}).
     */
    private static function lastRejected(Actor $actor, string $idempotencyKey): ?stdClass
    {
        $owner = Owner::of($actor);

        $row = DB::table($owner->invocationTable)
            ->where($owner->column, $owner->id)
            ->where('idempotency_key', $idempotencyKey)
            ->whereIn('outcome', [Outcome::RejectedHardLimit->value, Outcome::RejectedSignature->value, Outcome::Rejected->value])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        return $row instanceof stdClass ? $row : null;
    }
}
