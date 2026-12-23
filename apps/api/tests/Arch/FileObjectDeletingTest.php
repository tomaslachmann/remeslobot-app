<?php

use Tests\Support\Arch\PhpFiles;
use Tests\TestCase;

/*
 * Obsah souboru (`file_objects`) přejde do výmazu (`deleting`) jen ve dvou akcích (review PR #1966, L4): výmaz
 * posledního souboru (`DeleteFile`, ptá se retenční třídy) a převod obrázku na JPEG (`RecordConversion`, rozhodnutí
 * zakladatele 13. 12.: originál se po převodu smaže i u tříd, které výmaz nedovolují). Třetí cesta by obešla retenci
 * potichu, proto ji test shodí. Výmaz člověka (#1569) jde přes `DeleteFile::remove()`, které se třídy neptá, a smí ho
 * volat jen krok výmazu. Hledá zápis stavu (`=> FileObjectStatus::Deleting` nebo `=> 'deleting'`), čtení ne.
 */

uses(TestCase::class);

test('obsah souboru posílá do výmazu jen DeleteFile a RecordConversion', function () {
    $writers = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file instanceof SplFileInfo && $file->getExtension() === 'php'
            && preg_match("/=>\s*(FileObjectStatus::Deleting\b|'deleting')/", (string) file_get_contents($file->getPathname())) === 1) {
            $writers[] = substr($file->getPathname(), strlen(app_path()) + 1);
        }
    }
    sort($writers);

    $removers = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'DeleteFile::remove(')));

    expect($removers)->toBe(['app/Domain/Files/PersonErasure/FilesErasureStep.php'])
        ->and($writers)->toBe(['Domain/Files/Internal/Actions/DeleteFile.php', 'Domain/Files/Internal/Actions/RecordConversion.php']);
});
