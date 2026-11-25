<?php

namespace App\Domain\Documents\Pdf;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Otisk složky pro záznam renderu dokladu (#1452): sha256 přes relativní cesty a obsah všech souborů, seřazené.
 * Stejná složka dá stejný otisk na každém stroji a v jakémkoli umístění; změna, přidání nebo přejmenování
 * kteréhokoli souboru ho změní. Šablona ({@see PdfSource::templateVersion()}) i písma rendereru.
 */
final class DirectoryDigest
{
    public static function of(string $directory): string
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($directory) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files, SORT_STRING);

        return hash('sha256', (string) json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
