<?php

namespace App\Domain\BusinessRegister;

use App\Domain\Actions\Rejection;

/**
 * Hodnota není platné IČO. Hodnotu zpráva neopakuje: u OSVČ je IČO osobní údaj (ADR 0040).
 */
final class InvalidIco extends Rejection
{
    public const string CODE = 'invalid_ico';

    public static function create(): self
    {
        return new self(self::CODE, 'IČO nemá osm číslic se správnou kontrolní číslicí.');
    }
}
