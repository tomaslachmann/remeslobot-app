<?php

namespace Tests\Support\Database;

use App\Support\Tenancy\Connections;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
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

    /**
     * Vrátí migraci `$name` a všechny pozdější v opačném pořadí jako `migrate:rollback`, i se zápisem
     * v tabulce migrací. Pro test, který musí sáhnout na starou migraci, na níž pozdější staví:
     * `restore()` pak schéma vrátí přesně podle všech migrací, i těch, které přibudou.
     */
    public static function rollbackFrom(string $name): void
    {
        $owner = DB::connection(Connections::OWNER);
        $later = $owner->table('migrations')->where('migration', '>=', $name)->orderByDesc('migration')->pluck('migration');
        foreach ($later as $migration) {
            self::down($migration);
            $owner->table('migrations')->where('migration', $migration)->delete();
        }
    }

    /** Doběhne všechny nespuštěné migrace, jak to dělá `migrate`. */
    public static function restore(): void
    {
        Artisan::call('migrate', ['--database' => Connections::OWNER, '--force' => true]);
    }

    private static function run(string $name, string $direction): void
    {
        $migration = require database_path("migrations/{$name}.php");
        if (! $migration instanceof Migration) {
            throw new RuntimeException("Migrace {$name} není migrace.");
        }
        // Jen dopředná migrace: rollback ji stejně jako `Migrator` Laravelu přeskočí a `migrate` ji pustí znovu.
        if ($direction === 'down' && ! method_exists($migration, 'down')) {
            return;
        }
        if (! method_exists($migration, $direction)) {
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
