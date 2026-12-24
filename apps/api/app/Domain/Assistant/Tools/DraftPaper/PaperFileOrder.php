<?php

namespace App\Domain\Assistant\Tools\DraftPaper;

use App\Domain\Ai\ToolCall;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Papers;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Papers\Pdf\RenderPaperPdf;

/**
 * Soubor dokumentu v jiném formátu než PDF, o který si řemeslník řekl („pošli mi to ve Wordu“, #2287): pole `format`
 * nástroje `draft_paper`. Formáty dává registr {@see PaperFormats}; PDF mezi nimi není, vzniká samo s každou verzí.
 */
final readonly class PaperFileOrder
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK = 'Když řemeslník chce dokument ve Wordu, pošli format docx, u hotového dokumentu jen s paper_id. Stejně to zkusíš znovu, když se Word nepodařilo vytvořit. ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' Soubor %s téhle verze si řemeslník stáhne tady v rozhovoru pod kartou dokumentu; když ještě není hotový, bude za chvilku.';

    public function __construct(private PaperFormats $formats) {}

    /** @return array<string, mixed> schéma pole `format` */
    public function field(): array
    {
        return ['type' => ['string', 'null'], 'enum' => [...$this->names(), null], 'description' => 'docx, když řemeslník chce dokument ve Wordu; jinak null. PDF vzniká vždy samo.'];
    }

    /** Formát z volání, nebo `null`, když o žádný nejde nebo ho neumíme. */
    public function wanted(ToolCall $call): ?string
    {
        $format = $call->input['format'] ?? null;

        return is_string($format) && in_array($format, $this->names(), true) ? $format : null;
    }

    /** Vyžádá soubor poslední verze a vrátí o něm větu pro model, nebo prázdný text. Volá se v kontextu firmy; obnovený tah nic nezdvojí. */
    public function place(ToolCall $call, string $companyId, string $paperId): string
    {
        $format = $this->wanted($call);
        if ($format === null) {
            return '';
        }
        RenderPaperPdf::order($companyId, Papers::find($paperId)->latestVersion(), $format);

        return sprintf(self::SAID, $format);
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_values(array_diff($this->formats->names(), [PaperRenders::PDF]));
    }
}
