<?php

namespace App\Domain\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Kdo za příkazem firmy stál jako člověk: člen firmy, který ho provedl sám, nebo za kterého ho
 * provedla Bára ({@see Actor::actsForUser()}). Jediné místo, kudy se na autora záznamu příkazu
 * ptá jiný modul; do tabulky záznamů sám nesahá.
 */
final class InvocationAuthors
{
    private const array FOR_USER = [ActorKind::Tradesman, ActorKind::Assistant];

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

        $rows = DB::table('action_invocations')
            ->whereIn('id', $invocationIds)
            ->whereIn('actor_kind', array_map(fn (ActorKind $kind) => $kind->value, self::FOR_USER))
            ->whereNotNull('actor_id')
            ->get(['id', 'actor_id']);
        $users = [];
        foreach ($rows as $row) {
            if (is_string($row->id) && is_string($row->actor_id)) {
                $users[$row->id] = $row->actor_id;
            }
        }

        return $users;
    }
}
