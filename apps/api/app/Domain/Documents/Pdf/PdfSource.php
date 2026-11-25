<?php

namespace App\Domain\Documents\Pdf;

use DateTimeImmutable;
use FilesystemIterator;
use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Co se renderuje: složka šablony, data, přílohy a čas vzniku PDF.
 *
 * Renderer dá šabloně jeden kořen, mimo který nic nepřečte: obsah složky `$template` (vstup je
 * `main.typ`), data v `data.json` a každou přílohu jako `attachments/{jméno}`. Šablona přílohu
 * vloží sama (`pdf.attach`) se svým typem a vztahem k dokladu; jméno přílohy zná z dat.
 *
 * Čas vzniku je jediný čas v PDF (u dokladu čas vystavení). Stejný zdroj tak dá stejné bajty.
 */
final readonly class PdfSource
{
    /** Jméno přílohy je i jméno souboru: bez cesty, skrytých souborů a konce řádku. */
    private const string ATTACHMENT_NAME = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/';

    /** Jména, která v kořeni renderu zakládá renderer; šablona je mít nesmí. */
    public const array RESERVED = ['data.json', 'attachments', 'document.pdf'];

    /**
     * @param  string  $template  absolutní cesta ke složce šablony s `main.typ`
     * @param  array<string, mixed>  $data  data pro šablonu, zapsaná jako JSON
     * @param  array<string, string>  $attachments  obsah příloh podle jména souboru
     */
    public function __construct(
        public string $template,
        public array $data,
        public array $attachments,
        public DateTimeImmutable $createdAt,
    ) {
        if (! is_file($template.'/main.typ')) {
            throw new InvalidArgumentException('Složka šablony PDF nemá main.typ.');
        }
        foreach (self::RESERVED as $reserved) {
            if (file_exists($template.'/'.$reserved)) {
                throw new InvalidArgumentException("Složka šablony PDF nesmí mít {$reserved}, to jméno zakládá renderer.");
            }
        }
        foreach (array_keys($attachments) as $name) {
            if (preg_match(self::ATTACHMENT_NAME, $name) !== 1) {
                throw new InvalidArgumentException('Jméno přílohy PDF musí být jméno souboru bez cesty.');
            }
        }
    }

    /**
     * Otisk šablony (#1452): sha256 přes relativní cesty a obsah všech souborů složky `$template`, seřazené.
     * Stejná šablona dá stejný otisk na každém stroji; změna kteréhokoli souboru šablony ho změní.
     */
    public function templateVersion(): string
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->template, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($this->template) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files, SORT_STRING);

        return hash('sha256', (string) json_encode($files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
