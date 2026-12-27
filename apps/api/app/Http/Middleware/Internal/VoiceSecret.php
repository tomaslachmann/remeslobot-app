<?php

namespace App\Http\Middleware\Internal;

use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Společná pravidla sdílených tajemství služby `voice` (#2446, #255): aspoň 32 znaků, bez nastaveného neprojde nikdo
 * a každé odmítnutí je `warning` v logu jen s kódem důvodu.
 */
final class VoiceSecret
{
    private const int MIN_LENGTH = 32;

    /**
     * @param  string  $name  klíč v `services.voice`
     * @param  Closure(string $secret): ?string  $refusal  kód důvodu odmítnutí, `null` = požadavek je pravý
     */
    public static function accepts(string $name, Closure $refusal): bool
    {
        $secret = config("services.voice.{$name}");
        $reason = is_string($secret) && strlen(trim($secret)) >= self::MIN_LENGTH ? $refusal($secret) : 'not_configured';
        if ($reason !== null) {
            Log::warning('Požadavek služby voice odmítnut.', ['reason' => $reason]);
        }

        return $reason === null;
    }
}
