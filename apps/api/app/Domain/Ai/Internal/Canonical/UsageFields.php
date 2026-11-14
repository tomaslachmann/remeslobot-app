<?php

namespace App\Domain\Ai\Internal\Canonical;

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Internal\JsonFields;
use App\Domain\Ai\Usage;
use stdClass;

/**
 * Spotřeba v kanonickém záznamu odpovědi ({@see Codec}): jediné místo, kde se její tvar čte
 * a píše. Verze 3 pojmenovala zápis do cache podle životností jednoho providera (#135), od
 * verze 4 je podle `CacheLifetime` (#754). Záznamy verze 3 dožijí retencí `model_calls` a tahy
 * se z nich obnovují, proto se čtou dál.
 *
 * Tabulka klíčů je jediný seznam verzí, které kodek přečte ({@see Codec::readableVersions()}):
 * nová verze formátu sem patří, i když spotřebu nemění.
 */
final class UsageFields
{
    /** Klíče zápisu do krátké a dlouhé cache podle verze formátu. */
    private const array CACHE_WRITE_KEYS = [
        3 => ['cache_write_5m_tokens', 'cache_write_1h_tokens'],
        4 => ['cache_write_short_tokens', 'cache_write_long_tokens'],
    ];

    /**
     * Verze formátu, jejichž spotřebu umí přečíst.
     *
     * @return list<int>
     */
    public static function versions(): array
    {
        return array_keys(self::CACHE_WRITE_KEYS);
    }

    /**
     * @throws UnsupportedFormatVersion když spotřebu té verze přečíst neumí
     */
    public static function read(stdClass $usage, int $version): Usage
    {
        [$short, $long] = self::keys($version);

        return new Usage(
            inputTokens: JsonFields::int($usage, 'input_tokens'),
            outputTokens: JsonFields::int($usage, 'output_tokens'),
            cacheReadTokens: JsonFields::int($usage, 'cache_read_tokens'),
            cacheWriteShortTokens: JsonFields::int($usage, $short),
            cacheWriteLongTokens: JsonFields::int($usage, $long),
        );
    }

    /**
     * Spotřeba ve verzi formátu `$version`.
     *
     * @return array<string, int>
     *
     * @throws UnsupportedFormatVersion když tu verzi tabulka klíčů nezná
     */
    public static function write(Usage $usage, int $version): array
    {
        [$short, $long] = self::keys($version);

        return [
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cache_read_tokens' => $usage->cacheReadTokens,
            $short => $usage->cacheWriteShortTokens,
            $long => $usage->cacheWriteLongTokens,
        ];
    }

    /**
     * @return array{0: string, 1: string} klíč krátké a dlouhé cache
     *
     * @throws UnsupportedFormatVersion když tu verzi tabulka klíčů nezná
     */
    private static function keys(int $version): array
    {
        return self::CACHE_WRITE_KEYS[$version] ?? throw UnsupportedFormatVersion::found($version);
    }
}
