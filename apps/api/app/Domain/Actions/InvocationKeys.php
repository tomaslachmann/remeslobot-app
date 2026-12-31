<?php

namespace App\Domain\Actions;

use Illuminate\Database\Query\Builder;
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

    /** Zpráva z klíče {@see self::fromMessage()}; u klíče jiného tvaru to zpráva není, ověří ji ten, kdo ji čte. */
    public static function messageId(string $key): ?string
    {
        return explode(':', $key, 3)[1] ?? null;
    }

    /**
     * Je příkaz pod klíčem `$key` vyřízený, od kohokoli z firmy: prošel, nebo ho akce odmítla kódem `$rejectedCode`, po kterém
     * ho nemá smysl opakovat? Čte ve firmě z `CompanyContext::run()` volajícího.
     */
    public static function settled(string $key, string $rejectedCode): bool
    {
        return DB::table('action_invocations')->where('idempotency_key', $key)
            ->where(fn (Builder $query) => $query->where('outcome', Outcome::Ok->value)
                ->orWhere(fn (Builder $rejected) => $rejected->where('outcome', Outcome::Rejected->value)->where('result->code', $rejectedCode)))
            ->exists();
    }

    /** Klíč příkazu `$invocationId`, nebo `null`, když ho nemá nebo záznam není. Čte ve firmě z `CompanyContext::run()` volajícího. */
    public static function of(string $invocationId): ?string
    {
        $key = DB::table('action_invocations')->where('id', $invocationId)->value('idempotency_key');

        return is_string($key) ? $key : null;
    }
}
