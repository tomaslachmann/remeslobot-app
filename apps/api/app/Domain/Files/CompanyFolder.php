<?php

namespace App\Domain\Files;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

/**
 * Složka firmy na soukromém disku souborů (`files.root/<firma>`): leží v ní všechny její soubory. Maže se celá jen
 * s firmou (#1627), až když v databázi není; jednotlivý soubor maže {@see Files}.
 */
final readonly class CompanyFolder
{
    /** Smaže složku se vším. Chybějící je v pořádku, složka, která smazat nejde, je výjimka. */
    public function erase(string $companyId): void
    {
        self::delete(rtrim(Config::string('files.root'), '/'), $companyId);
    }

    /** Smaže složku firmy v adresáři `$parent`; stejně leží i jiná data firmy na tomtéž disku (exporty). */
    public static function delete(string $parent, string $companyId): void
    {
        if (! Str::isUuid($companyId)) {
            throw new LogicException('Složka firmy má jméno jen z platného ID.');
        }
        $path = $parent.'/'.strtolower($companyId);
        File::deleteDirectory($path);
        clearstatcache();
        if (file_exists($path) || is_link($path)) {
            throw new RuntimeException("Složku firmy {$path} nejde smazat.");
        }
    }
}
