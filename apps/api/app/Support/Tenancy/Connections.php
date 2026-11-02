<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Spojení do databáze. Každé se přihlašuje jinou rolí, a má proto jiná práva (ADR 0011, 0035, 0038).
 */
final class Connections
{
    /** Aplikace: role bez BYPASSRLS, všechno čte a zapisuje pod RLS. */
    public const string APP = 'pgsql';

    /** Zápis technických logů mimo transakci volajícího, pod rolí aplikace. Čte se přes {@see self::APP}. */
    public const string LOG = 'pgsql_log';

    /** Vlastník schématu: jen migrace a údržba. */
    public const string OWNER = 'pgsql_owner';

    /** Mazání po retenci: obchází RLS, ale smí jen to, co jí výslovně povolí migrace. */
    public const string RETENTION = 'pgsql_retention';

    /**
     * Retenční spojení bez role selže srozumitelně při prvním použití. Bez role by se PDO
     * přihlásilo jako uživatel procesu; aplikace přitom retenci při startu nepotřebuje.
     */
    public static function register(DatabaseManager $db, ConnectionFactory $factory): void
    {
        $db->extend(self::RETENTION, function (array $config, string $name) use ($factory) {
            $username = $config['username'] ?? null;

            if (! is_string($username) || $username === '') {
                throw new LogicException("Spojení {$name} nemá roli: nastav DB_RETENTION_USERNAME (nebo DB_RETENTION_URL).");
            }

            return $factory->make($config, $name);
        });
    }
}
