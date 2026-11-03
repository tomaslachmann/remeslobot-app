<?php

namespace App\Support\Random;

/** Náhodný řetězec z CSPRNG v base64url bez zarovnání (tokeny, nonce). */
final class RandomToken
{
    /** @param  int<1, max>  $bytes */
    public static function urlSafe(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
