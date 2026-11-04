<?php

namespace App\Domain\Ai\Internal\Transport\Http;

use App\Domain\Ai\Internal\Provider\Images;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

/** Společná konfigurace obrazu a streamovaného transportu poskytovatelů. */
final class ProviderServices
{
    public static function images(): Images
    {
        return new Images(Storage::disk(Config::string('ai.images.disk')));
    }

    public static function transport(string $driver, string $baseUrl, Authentication $authentication): StreamingHttpTransport
    {
        return new StreamingHttpTransport(
            $baseUrl,
            $authentication,
            Config::integer("ai.{$driver}.timeout"),
            Config::integer("ai.{$driver}.connect_timeout"),
            Config::integer("ai.{$driver}.read_timeout"),
            Config::integer("ai.{$driver}.max_retries"),
        );
    }
}
