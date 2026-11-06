<?php

namespace Tests\Support\Database;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Jedna migrace pustěná ručně pod vlastníkem schématu, jako ji pouští `migrate`: v transakci,
 * takže selhání nenechá schéma napůl. Pro testy migrace nad daty (s `CleanDatabase`, bez
 * obalující transakce).
 */
final class OwnerMigration
{
    public static function up(string $name): void
    {
        self::run($name, 'up');
    }

    public static function down(string $name): void
    {
        self::run($name, 'down');
    }

    private static function run(string $name, string $direction): void
    {
        $migration = require database_path("migrations/{$name}.php");
        if (! $migration instanceof Migration || ! method_exists($migration, $direction)) {
            throw new RuntimeException("Migrace {$name} nemá {$direction}().");
        }
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection(Connections::OWNER);

        try {
            DB::connection(Connections::OWNER)->transaction(fn () => $migration->{$direction}());
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
