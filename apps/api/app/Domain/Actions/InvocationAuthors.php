<?php

namespace App\Domain\Actions;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kdo za příkazem firmy stál jako člověk: člen firmy, který ho provedl sám, nebo za kterého ho
 * provedla Bára; co to znamená, říká jen {@see Actor::actsForUser()}. Jediné místo, kudy se na autora záznamu příkazu
 * ptá jiný modul; do tabulky záznamů sám nesahá.
 */
final class InvocationAuthors
{
    /**
     * ID záznamu příkazu => ID uživatele. Příkaz, za kterým žádný člen nestál (zákazník, systém,
     * Bára sama za sebe), v seznamu chybí. Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @param  list<string>  $invocationIds
     * @return array<string, string>
     */
    public static function users(array $invocationIds): array
    {
        if ($invocationIds === []) {
            return [];
        }

        /** @var Collection<int, object{id: string, company_id: string, actor_kind: string, actor_id: string}> $rows */
        $rows = DB::table('action_invocations')->whereIn('id', $invocationIds)->whereNotNull('actor_id')->get(['id', 'company_id', 'actor_kind', 'actor_id']);
        $users = [];
        foreach ($rows as $row) {
            if ((new Actor(ActorKind::from($row->actor_kind), $row->company_id, $row->actor_id))->actsForUser()) {
                $users[$row->id] = $row->actor_id;
            }
        }

        return $users;
    }
}
