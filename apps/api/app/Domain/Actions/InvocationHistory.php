<?php

namespace App\Domain\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Historie povedených příkazů jednoho typu nad jednou věcí: každý příkaz s předchozím příkazem téže věci (jeho vstup
 * je znění před). Jediné místo, kudy se na vstupy příkazů čte po věcech; do tabulky záznamů sahá jen tady a
 * {@see InvocationAuthors}. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * Věc je zakázka, tedy pole `jobId` ve vstupu příkazu; dotaz má přesně výraz indexu `action_invocations_job_history`. Pořadí je podle `id` (uuid7 z {@see Internal\InvocationLog}), tedy podle začátku příkazu,
 * ne dokončení: při souběhu dvou příkazů téže věci může `before` ukazovat na příkaz, který skončil později. Vstup, který akce zapomněla (ForgettableInput), je prázdný objekt.
 */
final class InvocationHistory
{
    /**
     * Povedené příkazy typu `$type` nad zakázkami `$things` od `$since`, od nejstaršího; `before` je vstup předchozího
     * povedeného příkazu téže věci, i staršího než `$since`, nebo `null`, když žádný nebyl. Má-li věc ve vstupu víc
     * souběžných hodnot (zápis poptávky po stranách), `$splitBy` je klíč vstupu, podle kterého se historie dělí
     * (`$unset`, když ho starší vstup nemá): předchozí příkaz je pak jen z téže hodnoty.
     *
     * @param  class-string<Action>  $type
     * @param  list<string>  $things  ID zakázek
     * @return list<array{at: CarbonImmutable, actor: Actor, input: array<string, mixed>, before: array<string, mixed>|null}>
     */
    public static function successions(string $type, array $things, CarbonImmutable $since, ?string $splitBy = null, string $unset = ''): array
    {
        if ($things === []) {
            return [];
        }
        /** @var list<object{created_at: string, actor_kind: string, company_id: string, actor_id: string|null, input: string, previous: string|null}> $rows */
        $rows = DB::select(self::sql(count($things), $splitBy !== null), [...($splitBy === null ? [] : [$splitBy, $unset]), $type, ...array_map(strtolower(...), $things), $since]);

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

    /**
     * Dotaz na `$count` zakázek; `outcome = 'ok'` je {@see Outcome::Ok} a musí sedět s podmínkou indexu
     * `action_invocations_job_history`. Veřejný jen pro test plánu dotazu.
     */
    public static function sql(int $count, bool $split = false): string
    {
        $in = implode(',', array_fill(0, $count, '?'));
        $partition = "lower(input->>'jobId')".($split ? ', coalesce(input->>cast(? as text), cast(? as text))' : '');

        return "select * from (
                select id, created_at, actor_kind, company_id, actor_id, input,
                       lag(input) over (partition by {$partition} order by id) as previous
                from action_invocations
                where command_type = ? and outcome = 'ok' and lower(input->>'jobId') in ({$in})
            ) as history where created_at >= ? order by id";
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
