<?php

namespace App\Support\Codes;

use Illuminate\Support\Facades\Config;

/**
 * Jednorázový číselný kód z SMS nebo e-mailu (přihlášení #13, ověření e-mailu #210): vygenerování z CSPRNG,
 * otisk HMAC klíčem aplikace a porovnání v konstantním čase. Kód sám se nikam neukládá, jen jeho otisk;
 * účel v otisku odděluje kódy různých použití, i kdyby se hodnota shodovala.
 */
final class OneTimeCode
{
    /** Kód o `$digits` číslicích včetně úvodních nul. */
    public static function generate(int $digits): string
    {
        return str_pad((string) random_int(0, 10 ** $digits - 1), $digits, '0', STR_PAD_LEFT);
    }

    public static function hash(string $purpose, string $value): string
    {
        return hash_hmac('sha256', "{$purpose}:{$value}", Config::string('app.key'));
    }

    /** Odpovídá `$value` uloženému otisku? V konstantním čase; bez otisku nikdy. */
    public static function matches(?string $hash, string $purpose, string $value): bool
    {
        return is_string($hash) && hash_equals($hash, self::hash($purpose, $value));
    }
}
