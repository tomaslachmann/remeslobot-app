<?php

namespace App\Domain\Documents\Lines;

use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Jediný zápis položek dokladu do `document_lines`: koncept faktury při úpravě (`DraftLines`, #1487) i vystavení
 * (`Issuance`). Staré položky dokladu smaže a nové vloží v pořadí seznamu, s pořadím od 1, měnou a firmou dokladu.
 * Volající drží zámek dokladu; položky vystaveného dokladu odmítne databáze (`document_line_immutable`).
 *
 * @phpstan-import-type ContentLine from DocumentContent
 */
final class DocumentLines
{
    /**
     * @param  list<ContentLine>  $lines  položky ve tvaru sloupců `document_lines`
     * @param  list<array<string, bool>>  $extra  další sloupce položky na stejném indexu (příznak odhadu sazby konceptu)
     */
    public static function replace(Document $document, array $lines, array $extra = []): void
    {
        DB::table('document_lines')->where('document_id', $document->id)->delete();
        DB::table('document_lines')->insert(array_map(fn (array $line, int $index) => [
            ...$line,
            ...($extra[$index] ?? []),
            'id' => (string) Str::uuid7(),
            'company_id' => $document->company_id,
            'document_id' => $document->id,
            'position' => $index + 1,
            'currency' => 'CZK',
        ], $lines, array_keys($lines)));
    }
}
