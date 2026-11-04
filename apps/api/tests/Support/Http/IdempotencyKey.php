<?php

namespace Tests\Support\Http;

use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Support\Str;

/** Hlavička idempotenčního klíče, jak ji posílá telefon u zápisového požadavku (#170, #414). */
final class IdempotencyKey
{
    /**
     * Hlavička s klíčem `$key`, bez něj s novým UUIDv7 (nová akce uživatele).
     *
     * @return array<string, string>
     */
    public static function header(?string $key = null): array
    {
        return [RequireIdempotencyKey::HEADER => $key ?? (string) Str::uuid7()];
    }
}
