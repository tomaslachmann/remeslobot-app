<?php

namespace Tests\Support\Compose;

use Symfony\Component\Yaml\Yaml;

/**
 * `docker-compose.yml` z kořene repa (v kontejneru připojený přes `DOCKER_COMPOSE_YML`).
 */
final class ComposeFile
{
    /** @return array<string, mixed> */
    public static function parse(): array
    {
        return Yaml::parseFile(env('DOCKER_COMPOSE_YML', base_path('../../docker-compose.yml')));
    }

    /** @return array<string, array<string, mixed>> */
    public static function services(): array
    {
        return self::parse()['services'];
    }
}
