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
 */
final class UsageFields
{
    /** Klíče zápisu do krátké a dlouhé cache podle verze formátu. */
    private const array CACHE_WRITE_KEYS = [
        3 => ['cache_write_5m_tokens', 'cache_write_1h_tokens'],
        4 => ['cache_write_short_tokens', 'cache_write_long_tokens'],
    ];

    /**
     * @throws UnsupportedFormatVersion když spotřebu té verze přečíst neumí
     */
    public static function read(stdClass $usage, int $version): Usage
    {
        [$short, $long] = self::CACHE_WRITE_KEYS[$version] ?? throw UnsupportedFormatVersion::found($version);

        return new Usage(
            inputTokens: JsonFields::int($usage, 'input_tokens'),
            outputTokens: JsonFields::int($usage, 'output_tokens'),
            cacheReadTokens: JsonFields::int($usage, 'cache_read_tokens'),
            cacheWriteShortTokens: JsonFields::int($usage, $short),
            cacheWriteLongTokens: JsonFields::int($usage, $long),
        );
    }

    /**
     * Spotřeba v současné verzi formátu.
     *
     * @return array<string, int>
     */
    public static function write(Usage $usage): array
    {
        [$short, $long] = self::CACHE_WRITE_KEYS[Codec::FORMAT_VERSION];

        return [
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cache_read_tokens' => $usage->cacheReadTokens,
            $short => $usage->cacheWriteShortTokens,
            $long => $usage->cacheWriteLongTokens,
        ];
    }
}
