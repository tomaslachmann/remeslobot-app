<?php

namespace App\Domain\Assistant\Tools\DraftPaper;

use App\Domain\Ai\ToolCall;
use App\Domain\Papers\Formats\PaperFormats;
use App\Domain\Papers\Papers;
use App\Domain\Papers\Pdf\RenderPaperPdf;

/**
 * Soubor dokumentu v jiném formátu než PDF, o který si řemeslník řekl („pošli mi to ve Wordu“, #2287): pole `format`
 * nástroje `draft_paper`. Formáty dává registr {@see PaperFormats::onRequest()}.
 */
final readonly class PaperFileOrder
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK = 'Když řemeslník chce dokument ve Wordu, pošli format docx, u hotového dokumentu jen s paper_id; stejné volání ho připraví znovu, když se ho nepodařilo vytvořit a řemeslník ho pořád chce. ';

    /** TODO(#746): změna textu pro model bez evalu. TODO(#2287): s Excelem vzít jméno formátu z jeho modulu, i v popisech výš a níž. */
    public const string SAID = ' Word téhle verze si řemeslník stáhne tady v rozhovoru; když ještě není hotový, bude za chvilku. Kdyby se ho nepodařilo vytvořit, řemeslník se to dozví a nový pokus vznikne, jen když ho bude chtít.';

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

        return self::SAID;
    }

    /** @return list<string> */
    private function names(): array
    {
        return array_keys($this->formats->onRequest());
    }
}
