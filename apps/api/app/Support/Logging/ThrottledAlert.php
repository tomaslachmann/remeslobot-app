<?php

namespace App\Support\Logging;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Kritické upozornění provozovateli nejvýš jednou za `$seconds` pod klíčem `$key` (chyba konfigurace,
 * vyčerpaný strop): opakovaná příčina log nezahltí. Značka je v cache, takže ji nevrátí rollback transakce.
 */
final class ThrottledAlert
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function critical(string $key, int $seconds, string $message, array $context = []): void
    {
        if (Cache::add($key, true, $seconds)) {
            Log::critical($message, $context);
        }
    }
}
