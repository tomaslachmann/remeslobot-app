<?php

namespace Tests\Support;

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Testy mažou data. Nikdy nesmí sáhnout na jinou než testovací databázi,
 * ani přes `DB_OWNER_URL` nebo `DB_RETENTION_URL` z lokálního `.env`.
 */
final class TestDatabaseGuard
{
    /** Spojení, která v testech mažou: vlastník (úklid, migrace) a retenční role (`model:prune`). */
    private const DELETING_CONNECTIONS = [Connections::OWNER, Connections::RETENTION];

    public static function verify(): void
    {
        $application = DB::connection()->getDatabaseName();

        foreach (self::DELETING_CONNECTIONS as $connection) {
            $database = DB::connection($connection)->selectOne('select current_database() as db')->db;

            if (! str_ends_with($application, '_test') || $database !== $application) {
                throw new RuntimeException("Testy běží proti {$application} ({$connection} proti {$database}), ne proti testovací databázi. Zkontroluj DB_*_URL v .env nebo v prostředí.");
            }
        }
    }
}
