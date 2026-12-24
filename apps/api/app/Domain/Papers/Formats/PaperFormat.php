<?php

namespace App\Domain\Papers\Formats;

use App\Domain\Documents\Pdf\PdfSource;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Papers\PapersServiceProvider;
use App\Support\Registry\Named;

/**
 * Formát souboru, do kterého se verze dokumentu vykreslí (CONTEXT: Dokument, #2287): PDF, Word. Jméno je i přípona
 * souboru, jméno formátu v modulu souborů (`ContentFormats`, odtud typ obsahu) a hodnota `paper_renders.format`. Modul
 * leží v podsložce `Formats/<Formát>` a registruje se pod {@see PapersServiceProvider::FORMATS}; uložení,
 * neměnnost a výmaz jsou společné a podle formátu se nevětví.
 */
interface PaperFormat extends Named
{
    /**
     * Soubor a čím vznikl. Stejný zdroj dá stejné bajty.
     *
     * @param  PdfSource  $source  data tisku, fotky a čas verze; šablona Typstu v něm patří jen PDF
     * @return array{string, string, string} obsah, otisk šablony (sha256), verze rendereru
     *
     * @throws RenderFailed
     */
    public function render(PdfSource $source): array;

    /** Vzniká sám s každou verzí dokumentu (PDF)? Ostatní jen na žádost ({@see PaperFormats::onRequest()}). */
    public function rendersItself(): bool;

    /** Věta řemeslníkovi v oznámení i při čtení, když soubor nevznikl ani po všech pokusech. */
    public function failureText(): string;
}
