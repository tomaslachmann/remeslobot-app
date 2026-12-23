<?php

namespace App\Domain\Documents\Pdf;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Co se renderuje: složka šablony, data, přílohy a čas vzniku PDF.
 *
 * Renderer dá šabloně jeden kořen, mimo který nic nepřečte: obsah složky `$template` (vstup je
 * `main.typ`), data v `data.json` a každou přílohu jako `attachments/{jméno}`. Šablona přílohu
 * vloží sama (`pdf.attach`) se svým typem a vztahem k dokladu; jméno přílohy zná z dat. Šablony tištěných dokumentů
 * berou data z `parts/printable.typ`, kde je text jen ze znaků, které písma mají (`characters.txt` od rendereru).
 *
 * Čas vzniku je jediný čas v PDF (u dokladu čas vystavení). Stejný zdroj tak dá stejné bajty.
 */
final readonly class PdfSource
{
    /** Jméno přílohy je i jméno souboru: bez cesty, skrytých souborů a konce řádku. */
    private const string ATTACHMENT_NAME = '/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/';

    /** Jména, která v kořeni renderu zakládá renderer; šablona je mít nesmí. */
    public const array RESERVED = ['data.json', 'characters.txt', 'attachments', 'document.pdf'];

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

    /** Otisk šablony (#1452), viz {@see DirectoryDigest}. Písma do něj nepatří, nese je verze rendereru. */
    public function templateVersion(): string
    {
        return DirectoryDigest::of($this->template);
    }
}
