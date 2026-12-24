<?php

namespace App\Domain\Assistant\Tools\DraftPaper;

use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Papers\Pdf\RenderPaperPdf;

/**
 * Nový pokus o PDF, které se nepovedlo (#2286, „Řekněte mi a zkusím to znovu.“): `draft_paper`, který nic nezapíše
 * (jen `paper_id` nebo stejný obsah), ho pošle k renderu znovu. Nová verze se renderuje sama. Volá se v kontextu firmy.
 */
final class PaperPdfRetry
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ASK = 'Když se PDF dokumentu nepodařilo vytvořit a řemeslník to chce zkusit znovu, zavolej draft_paper jen s paper_id. ';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string SAID = ' PDF téhle verze se dřív nepodařilo vytvořit, teď ho zkouším vytvořit znovu; hotové ještě není.';

    /** Věta k výsledku, když pokus odešel, jinak nic. Klíč volání odliší vyžádaný pokus od opakování úlohy ve frontě. */
    public static function sentence(string $paperId, ToolRun $run): string
    {
        return RenderPaperPdf::retryFailed($run->turn->companyId, $paperId, $run->idempotencyKey) ? self::SAID : '';
    }
}
