<?php

namespace App\Domain\Actions;

use Illuminate\Support\Facades\DB;

/**
 * Idempotenční klíč záznamu příkazu: jediné místo, kudy se na něj ptá jiný modul; do tabulky záznamů sám nesahá.
 * Klíč nese, odkud příkaz přišel (třeba `turn:{turn_id}:…` u volání nástroje v tahu); co znamená, ví ten, kdo ho
 * skládá. Vnořený příkaz klíč nemá.
 */
final class InvocationKeys
{
    /** Tentýž zápis z téže zprávy má stejný klíč i při více voláních nástroje. */
    public static function fromMessage(string $operation, string $messageId, string ...$parts): string
    {
        return implode(':', [$operation, $messageId, ...$parts]);
    }

    /**
     * Výsledky úspěšných příkazů z konkrétní zprávy. Čte ve firmě z kontextu volajícího.
     *
     * @param  class-string<Action>  $type
     * @return list<array<string, mixed>>
     */
    public static function resultsFromMessage(Actor $actor, string $type, string $operation, string $messageId): array
    {
        $prefix = self::fromMessage($operation, $messageId).':';

        return array_values(DB::table('action_invocations')->where('command_type', $type)->where('actor_id', $actor->id)
            ->where('actor_kind', $actor->kind->value)->where('outcome', Outcome::Ok->value)
            ->whereRaw('starts_with(idempotency_key, ?)', [$prefix])->orderByDesc('id')->limit(8)->pluck('result')
            ->map(static function (mixed $result): array {
                /** @var array<string, mixed> $data */
                $data = is_string($result) ? json_decode($result, true, flags: JSON_THROW_ON_ERROR) : [];

                return $data;
            })->all());
    }

    /** Klíč příkazu `$invocationId`, nebo `null`, když ho nemá nebo záznam není. Čte ve firmě z `CompanyContext::run()` volajícího. */
    public static function of(string $invocationId): ?string
    {
        $key = DB::table('action_invocations')->where('id', $invocationId)->value('idempotency_key');

        return is_string($key) ? $key : null;
    }
}
