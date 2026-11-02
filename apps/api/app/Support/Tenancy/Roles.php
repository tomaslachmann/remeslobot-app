<?php

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Support\ConfigurationUrlParser;
use Illuminate\Support\Facades\Config;
use LogicException;

/**
 * Role v databázi, kterým migrace dávají nebo berou práva. Zakládá je
 * `docker/postgres/roles.sql` (README, Role v databázi mimo Docker). Spojení se k nim
 * přihlašují: {@see Connections::APP} a {@see Connections::LOG} jako {@see self::APP},
 * {@see Connections::RETENTION} jako {@see self::RETENTION}.
 */
final class Roles
{
    /** Aplikace: bez BYPASSRLS, všechno čte a zapisuje pod RLS. */
    public const string APP = 'remeslobot_app';

    /** Mazání po retenci: BYPASSRLS, ale jen práva, která jí dá migrace. */
    public const string RETENTION = 'remeslobot_retention';

    /** Spojení, která se k roli přihlašují. */
    private const array CONNECTIONS = [
        self::APP => [Connections::APP, Connections::LOG],
        self::RETENTION => [Connections::RETENTION],
    ];

    /**
     * Před změnou práv v migraci: spojení, která se k rolím přihlašují, musí mít v konfiguraci
     * (i po rozparsování `url`) právě tu roli, nebo žádného uživatele, role musí v `pg_roles` existovat a migrace nesmí
     * běžet pod žádnou z nich (vzala by si práva sama sobě). Jinak selže nahlas; tichý přeskok
     * by nechal tabulku s nečekanými právy. Přihlašovací údaje rolí nepotřebuje.
     *
     * @param  list<string>  $roles
     */
    public static function assertMigratable(Connection $db, string $table, array $roles): void
    {
        foreach ($roles as $role) {
            foreach (self::CONNECTIONS[$role] ?? [] as $connection) {
                $username = self::username($connection);

                if ($username !== null && $username !== $role) {
                    throw new LogicException(sprintf(
                        'Migrace tabulky %s dává práva roli %s, ale spojení %s se přihlašuje jako %s. Jména rolí jsou pevná (App\Support\Tenancy\Roles): oprav uživatele v .env (DB_USERNAME, DB_RETENTION_USERNAME).',
                        $table,
                        $role,
                        $connection,
                        $username,
                    ));
                }
            }
        }

        /** @var list<string> $existing */
        $existing = $db->table('pg_roles')->whereIn('rolname', $roles)->pluck('rolname')->all();
        $missing = array_diff($roles, $existing);

        if ($missing !== []) {
            throw new LogicException(sprintf(
                'Migrace tabulky %s potřebuje role %s: založ je podle docker/postgres/roles.sql (README, Role v databázi mimo Docker).',
                $table,
                implode(', ', $missing),
            ));
        }

        $migrator = $db->scalar('select current_user');
        if (in_array($migrator, $roles, true)) {
            throw new LogicException(sprintf(
                'Migrace tabulky %s běží pod rolí %s, které mění práva. Spusť ji jako vlastník schématu (--database=%s).',
                $table,
                $migrator,
                Connections::OWNER,
            ));
        }
    }

    /**
     * Uživatel spojení tak, jak se s ním Laravel přihlásí: `url` (`DB_URL`) má přednost před
     * `username`. Prázdný řetězec je nevyplněný.
     */
    private static function username(string $connection): ?string
    {
        /** @var array<string, mixed> $config */
        $config = Config::array("database.connections.{$connection}");
        $username = (new ConfigurationUrlParser)->parseConfiguration($config)['username'] ?? null;

        return is_string($username) && $username !== '' ? $username : null;
    }
}
