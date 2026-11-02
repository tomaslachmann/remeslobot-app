<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Testy mažou data. Nikdy nesmí sáhnout na jinou než testovací databázi,
 * ani přes `DB_OWNER_URL` nebo `DB_RETENTION_URL` z lokálního `.env`.
 */
final class PojistkaTestovaciDatabaze
{
    /** Spojení, která v testech mažou: vlastník (úklid, migrace) a retenční role (`model:prune`). */
    private const MAZOU = [Connections::OWNER, Connections::RETENTION];

    public static function over(): void
    {
        $aplikace = DB::connection()->getDatabaseName();

        foreach (self::MAZOU as $spojeni) {
            $databaze = DB::connection($spojeni)->selectOne('select current_database() as db')->db;

            if (! str_ends_with($aplikace, '_test') || $databaze !== $aplikace) {
                throw new RuntimeException("Testy běží proti {$aplikace} ({$spojeni} proti {$databaze}), ne proti testovací databázi. Zkontroluj DB_*_URL v .env nebo v prostředí.");
            }
        }
    }
}
