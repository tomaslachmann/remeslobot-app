<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Záznam každého příkazu poslaného do `Actions::run`, i odmítnutého (ADR 0038).
 *
 * Idempotence: úspěšný výsledek se se stejným klíčem vrátí znovu a příkaz se
 * neprovede. Odmítnutí a konflikt se uloží, ale stejný příkaz se stejným klíčem
 * se po nápravě (povolená doba, podpis, aktuální verze) provede znovu. Klíč
 * nejde použít pro jiný příkaz.
 */
final class InvocationLog
{
    private const TABLE = 'action_invocations';

    public static function start(Actor $actor, Action $action, ?string $idempotencyKey): string|Result
    {
        $input = json_encode(get_object_vars($action), JSON_THROW_ON_ERROR);

        if ($idempotencyKey !== null && ($stored = self::stored($idempotencyKey)) !== null) {
            return self::resume($stored, $actor, $action, $input);
        }

        $id = (string) Str::uuid7();

        try {
            DB::transaction(fn () => DB::table(self::TABLE)->insert([
                'id' => $id,
                'company_id' => $actor->companyId,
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
            // Souběžný příkaz se stejným klíčem: počkali jsme na jeho commit.
            $stored = $idempotencyKey !== null ? self::stored($idempotencyKey) : null;

            return $stored !== null ? self::resume($stored, $actor, $action, $input) : throw $e;
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function finish(string $id, Outcome $outcome, array $data = [], ?string $reason = null): Result
    {
        DB::table(self::TABLE)->where('id', $id)->update([
            'outcome' => $outcome->value,
            'result' => json_encode($data, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'updated_at' => now(),
        ]);

        return new Result($outcome, $id, $data, $reason);
    }

    private static function resume(stdClass $row, Actor $actor, Action $action, string $input): string|Result
    {
        $sameCommand = $row->command_type === $action::class
            && $row->actor_kind === $actor->kind->value
            && $row->actor_id === $actor->id
            && DB::scalar('select ?::jsonb = ?::jsonb', [$row->input, $input]) === true;

        if (! $sameCommand) {
            throw new IdempotencyKeyConflict('Idempotenční klíč už patří jinému příkazu.');
        }

        $outcome = Outcome::from(is_string($row->outcome) ? $row->outcome : '');
        $id = is_string($row->id) ? $row->id : '';

        if ($outcome === Outcome::Pending) {
            throw new IdempotencyKeyConflict('Příkaz se stejným klíčem se právě provádí.');
        }

        if ($outcome !== Outcome::Ok) {
            DB::table(self::TABLE)->where('id', $id)->update([
                'outcome' => Outcome::Pending->value,
                'reason' => null,
                'result' => null,
                'updated_at' => now(),
            ]);

            return $id;
        }

        /** @var array<string, mixed> $data */
        $data = json_decode(is_string($row->result) ? $row->result : '[]', true, flags: JSON_THROW_ON_ERROR) ?? [];

        return new Result($outcome, $id, $data, replayed: true);
    }

    private static function stored(string $idempotencyKey): ?stdClass
    {
        $row = DB::table(self::TABLE)->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();

        return $row instanceof stdClass ? $row : null;
    }
}
