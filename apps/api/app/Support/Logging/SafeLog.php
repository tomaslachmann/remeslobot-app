<?php

namespace App\Support\Logging;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Log tam, kde jeho selhání nesmí shodit rozdělanou práci, třeba zaplacené volání modelu a zápis
 * jeho útraty. Když log nejde zapsat (plný disk, práva), zpráva jde aspoň do `error_log` procesu.
 */
final class SafeLog
{
    /**
     * @param  array<string, mixed>  $context
     */
    public static function critical(string $message, array $context = []): void
    {
        self::guarded(fn () => Log::critical($message, $context), $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public static function warning(string $message, array $context = []): void
    {
        self::guarded(fn () => Log::warning($message, $context), $message, $context);
    }

    /**
     * Nahlásí výjimku jako `report()`. Do `error_log` jde jen její třída, zpráva může nést obsah.
     */
    public static function report(Throwable $e): void
    {
        self::guarded(fn () => report($e), 'Výjimku se nepodařilo nahlásit.', ['exception' => $e::class]);
    }

    /**
     * @param  Closure(): void  $write
     * @param  array<string, mixed>  $context
     */
    private static function guarded(Closure $write, string $message, array $context): void
    {
        try {
            $write();
        } catch (Throwable) {
            error_log($message.' '.json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }
}
