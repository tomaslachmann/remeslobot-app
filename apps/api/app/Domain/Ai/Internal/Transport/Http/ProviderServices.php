<?php

namespace App\Domain\Ai\Internal\Transport\Http;

use Illuminate\Support\Facades\Config;

/** Společná konfigurace streamovaného transportu poskytovatelů. */
final class ProviderServices
{
    public static function transport(string $driver, string $baseUrl, Authentication $authentication): StreamingHttpTransport
    {
        return new StreamingHttpTransport(
            $baseUrl,
            $authentication,
            Config::integer("ai.{$driver}.timeout"),
            Config::integer("ai.{$driver}.connect_timeout"),
            // Nejdelší přípustné ticho mezi dvěma kusy streamu.
            Config::integer("ai.{$driver}.read_timeout"),
            Config::integer("ai.{$driver}.max_retries"),
        );
    }
}
