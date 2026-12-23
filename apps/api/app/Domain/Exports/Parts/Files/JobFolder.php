<?php

namespace App\Domain\Exports\Parts\Files;

use Normalizer;

/**
 * Složka zakázky v archivu (#1622): název zakázky a konec jejího ID, `Koupelna Nováková 9f3a1c2b`. Název píše člověk,
 * proto je v NFC (na Macu a Windows je to pak totéž jméno), bez znaků, které ve jménu složky být nesmí, a zkrácený. Dvě
 * zakázky téhož názvu odliší ID.
 */
final class JobFolder
{
    /** Nejdelší část z názvu zakázky ve znacích; celá cesta se tak vejde do mezí Windows. */
    private const int TITLE_LENGTH = 60;

    /** Konec UUID v7 je náhodný, začátek je čas. */
    private const int ID_LENGTH = 8;

    public static function name(string $jobId, string $title): string
    {
        $normalized = Normalizer::normalize($title, Normalizer::FORM_C);
        $safe = (string) preg_replace('~[\p{C}\s/\\\\:*?"<>|]+~u', ' ', is_string($normalized) ? $normalized : '');

        return trim(rtrim(mb_substr(trim($safe, ' .'), 0, self::TITLE_LENGTH), ' .').' '.substr($jobId, -self::ID_LENGTH));
    }
}
