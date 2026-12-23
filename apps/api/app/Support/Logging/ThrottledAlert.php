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
     * @return bool zda se upozornění zapsalo, nebo ho pod klíčem `$key` drží předchozí
     */
    public static function critical(string $key, int $seconds, string $message, array $context = []): bool
    {
        if (! Cache::add($key, true, $seconds)) {
            return false;
        }
        Log::critical($message, $context);

        return true;
    }
}
