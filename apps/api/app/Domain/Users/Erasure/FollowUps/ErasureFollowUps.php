<?php

namespace App\Domain\Users\Erasure\FollowUps;

use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Registr a průběh kroků po výmazu účtu (#1627). Účet už v databázi není, z údajů zbývá jen to, co krok potřebuje:
 * řádek zmizí hned po úspěchu, a když se krok nedaří, nejpozději po {@see self::KEEP_HOURS} hodinách. Nepovedený krok
 * se zkouší každou hodinu; nakonec se vzdá a ohlásí to provozu, výmaz samotný tím nic nezdrží.
 *
 * @extends NamedRegistry<ErasureFollowUp>
 */
final class ErasureFollowUps extends NamedRegistry
{
    private const int KEEP_HOURS = 24;

    private const int RETRY_HOURS = 1;

    /** Pustí kroky, na které je čas. Vrátí, kolik se jich nepovedlo. */
    public function run(): int
    {
        $now = CarbonImmutable::now();
        /** @var list<object{account_id: string, kind: string, payload: string, erased_at: string}> $due */
        $due = self::db()->select('select account_id, kind, payload, erased_at from account_erasure_follow_ups where next_attempt_at <= ? order by erased_at, account_id, kind', [$now]);
        $failed = 0;
        foreach ($due as $row) {
            $stored = self::db()->table('account_erasure_follow_ups')->where('account_id', $row->account_id)->where('kind', $row->kind);
            try {
                $this->get($row->kind)->complete($row->payload);
                $stored->delete();
            } catch (Throwable $error) {
                $failed++;
                report($error);
                $next = $now->addHours(self::RETRY_HOURS);
                if ($next->lessThan(CarbonImmutable::parse($row->erased_at)->addHours(self::KEEP_HOURS))) {
                    $stored->update(['next_attempt_at' => $next]);

                    continue;
                }
                $stored->delete();
                Log::critical('Krok po výmazu účtu se nepovedl a už se nezkusí, údaj k němu je smazaný.', ['user_id' => $row->account_id, 'kind' => $row->kind]);
            }
        }

        return $failed;
    }

    /** Zahodí všechno, co čeká: po obnově ze zálohy jsou to kroky výmazů, které už proběhly. */
    public function forget(): void
    {
        self::db()->table('account_erasure_follow_ups')->delete();
    }

    protected function kind(): string
    {
        return 'Krok po výmazu účtu';
    }

    protected function type(): string
    {
        return ErasureFollowUp::class;
    }

    /** Vymazaný účet kontext nemá; řádky vidí jen retenční role. */
    private static function db(): Connection
    {
        return DB::connection(Connections::RETENTION);
    }
}
