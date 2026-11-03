<?php

namespace App\Domain\Files\Internal\Storage;

use InvalidArgumentException;

final class StorageKey
{
    public static function for(string $company, string $sha256): string
    {
        $key = strtolower($company).'/'.substr($sha256, 0, 2).'/'.substr($sha256, 2, 2).'/'.$sha256;
        self::assertValid($key);

        return $key;
    }

    public static function assertValid(string $key): void
    {
        if (! preg_match('~^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/([0-9a-f]{2})/([0-9a-f]{2})/([0-9a-f]{64})$~', $key, $parts)
            || substr($parts[3], 0, 2) !== $parts[1] || substr($parts[3], 2, 2) !== $parts[2]) {
            throw new InvalidArgumentException('Neplatný klíč souboru.');
        }
    }
}
