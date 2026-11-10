<?php

namespace App\Domain\Actions;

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

        $rows = DB::table('action_invocations')->whereIn('id', $invocationIds)->whereNotNull('actor_id')->get(['id', 'company_id', 'actor_kind', 'actor_id']);
        $users = [];
        foreach ($rows as $row) {
            if (! is_string($row->id) || ! is_string($row->company_id) || ! is_string($row->actor_kind) || ! is_string($row->actor_id)) {
                continue;
            }
            if ((new Actor(ActorKind::from($row->actor_kind), $row->company_id, $row->actor_id))->actsForUser()) {
                $users[$row->id] = $row->actor_id;
            }
        }

        return $users;
    }
}
