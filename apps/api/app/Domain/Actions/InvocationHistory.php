<?php

namespace App\Domain\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Historie povedených příkazů jednoho typu nad jednou věcí: každý příkaz s předchozím příkazem téže věci (jeho vstup
 * je znění před). Jediné místo, kudy se na vstupy příkazů čte po věcech; do tabulky záznamů sahá jen tady a
 * {@see InvocationAuthors}. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * Věc je pole `$key` ve vstupu příkazu (třeba `jobId`). Vstup, který akce zapomněla (ForgettableInput), je prázdný objekt.
 */
final class InvocationHistory
{
    /**
     * Povedené příkazy typu `$type` nad věcmi `$things` od `$since`, od nejstaršího; `before` je vstup předchozího
     * povedeného příkazu téže věci, i staršího než `$since`, nebo `null`, když žádný nebyl.
     *
     * @param  class-string<Action>  $type
     * @param  list<string>  $things  hodnoty pole `$key`, malými písmeny
     * @return list<array{at: CarbonImmutable, actor: Actor, input: array<string, mixed>, before: array<string, mixed>|null}>
     */
    public static function successions(string $type, string $key, array $things, CarbonImmutable $since): array
    {
        if ($things === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($things), '?'));
        /** @var list<object{created_at: string, actor_kind: string, company_id: string, actor_id: string|null, input: string, previous: string|null}> $rows */
        $rows = DB::select(
            "select * from (
                select id, created_at, actor_kind, company_id, actor_id, input,
                       lag(input) over (partition by lower(input->>?) order by id) as previous
                from action_invocations
                where command_type = ? and outcome = ? and lower(input->>?) in ({$in})
            ) as history where created_at >= ? order by id",
            [$key, $type, Outcome::Ok->value, $key, ...$things, $since],
        );

        $successions = [];
        foreach ($rows as $row) {
            $successions[] = [
                'at' => CarbonImmutable::parse($row->created_at),
                'actor' => new Actor(ActorKind::from($row->actor_kind), $row->company_id, $row->actor_id),
                'input' => self::decoded($row->input) ?? [],
                'before' => self::decoded($row->previous),
            ];
        }

        return $successions;
    }

    /** @return array<string, mixed>|null */
    private static function decoded(?string $json): ?array
    {
        $value = $json === null ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed>|null $decoded */
        $decoded = is_array($value) ? $value : null;

        return $decoded;
    }
}
