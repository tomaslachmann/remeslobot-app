<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\Database;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\Trajectory\SeedReference;
use App\Domain\Evals\Kinds\Turn\World\Seeds;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * `outcome.database`: řádky v databázi firmy běhu (čte se aplikační rolí pod RLS, takže jen
 * její data). Každá položka: tabulka, rovnost sloupců (`payload->kind` čte JSON) a počet
 * řádků; bez `count` aspoň jeden. Tabulka bez RLS (třeba `queue_jobs`) by ukázala i řádky
 * jiných běhů, kontrola nad ní proto neprojde. Hodnota smí být ID ze seedu ({@see SeedReference}) a čas relativně k běhu
 * ({@see SeedTime::fill()}), aby kontrola poznala, že se změnil správný záznam.
 *
 * ```yaml
 * database:
 *   - {table: proposals, where: {type: question, payload->kind: handoff}, count: 1}
 *   - {table: assistant_turns, where: {state: done}, count: 2}
 *   - {table: appointment_days, where: {appointment_id: {fixture: appointments.0}, during: '[{time:+3 days 09:00},{time:+3 days 10:00})'}, count: 1}
 * ```
 */
final readonly class DatabaseCheck implements OutcomeCheck
{
    /** Jména tabulek a sloupců (strukturované identifikátory, ne jazyk). */
    private const string TABLE = '/^[a-z_][a-z0-9_]*$/';

    private const string COLUMN = '/^[a-z_][a-z0-9_]*(->[a-z0-9_]+)*$/';

    public function name(): string
    {
        return 'database';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $expectations = array_map(self::expectation(...), Shape::list($config, 'outcome.database', allowEmpty: false));

        return new PreparedOutcome(fn (TurnWorld $world): array => $world->read(fn () => array_values(array_filter(array_map(
            fn (array $expected) => self::failure($expected, $world->seeds),
            $expectations,
        )))), preflight: null);
    }

    /**
     * @return array{table: string, where: array<string, scalar|SeedReference|null>, count: int|null}
     */
    private static function expectation(mixed $value): array
    {
        $data = Shape::map($value, 'outcome.database', ['table', 'where', 'count']);
        $table = Shape::string($data['table'] ?? null, 'outcome.database.table');
        $where = Shape::map($data['where'] ?? null, 'outcome.database.where');
        $count = Shape::int($data['count'] ?? null, 'outcome.database.count', 0);

        if (preg_match(self::TABLE, $table) !== 1) {
            throw new InvalidArgumentException("`outcome.database.table` „{$table}“ není jméno tabulky.");
        }
        foreach ($where as $column => $value) {
            $expected = $where[$column] = SeedReference::fromValue($value, "outcome.database.where.{$column}") ?? SeedTime::fill($value);
            if (preg_match(self::COLUMN, $column) !== 1 || ! (is_scalar($expected) || $expected instanceof SeedReference || $expected === null)) {
                throw new InvalidArgumentException("`outcome.database.where` „{$column}“ má být sloupec s hodnotou.");
            }
        }

        /** @var array<string, scalar|SeedReference|null> $where */
        return ['table' => $table, 'where' => $where, 'count' => $count];
    }

    /**
     * @param  array{table: string, where: array<string, scalar|SeedReference|null>, count: int|null}  $expected
     */
    private static function failure(array $expected, Seeds $seeds): ?string
    {
        if (DB::scalar('select coalesce((select relrowsecurity from pg_class where oid = to_regclass(?)), false)', [$expected['table']]) !== true) {
            return "tabulka {$expected['table']} nemá data firmy pod RLS, kontrola by viděla i jiné běhy";
        }
        $query = DB::table($expected['table']);
        foreach ($expected['where'] as $column => $value) {
            $value = $value instanceof SeedReference ? $value->resolve($seeds) : $value;
            $value === null ? $query->whereNull($column) : $query->where($column, $value);
        }
        $actual = $query->count();
        $ok = $expected['count'] === null ? $actual > 0 : $actual === $expected['count'];

        return $ok ? null : sprintf(
            'v %s %s je %d řádků, čekáno %s',
            $expected['table'],
            json_encode($expected['where'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            $actual,
            $expected['count'] ?? 'aspoň 1',
        );
    }
}
