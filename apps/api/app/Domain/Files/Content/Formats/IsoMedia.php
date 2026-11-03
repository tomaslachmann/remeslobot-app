<?php

namespace App\Domain\Files\Content\Formats;

final class IsoMedia
{
    public static function hasAudioBrand(string $header): bool
    {
        return substr($header, 4, 4) === 'ftyp' && in_array(substr($header, 8, 4), ['M4A ', 'M4B ', 'M4P '], true);
    }
}
