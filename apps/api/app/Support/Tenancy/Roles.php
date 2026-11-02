<?php

namespace App\Support\Tenancy;

/**
 * Role v databázi, kterým migrace dávají práva. Zakládá je `docker/postgres/roles.sql`
 * (README, Role v databázi mimo Docker). Spojení se k nim přihlašují: {@see Connections::APP}
 * a {@see Connections::LOG} jako {@see self::APP}, {@see Connections::RETENTION} jako
 * {@see self::RETENTION}.
 */
final class Roles
{
    /** Aplikace: bez BYPASSRLS, všechno čte a zapisuje pod RLS. */
    public const string APP = 'remeslobot_app';

    /** Mazání po retenci: BYPASSRLS, ale jen práva, která jí dá migrace. */
    public const string RETENTION = 'remeslobot_retention';
}
