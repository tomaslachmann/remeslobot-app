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

    /**
     * Text výsledku volání, které nic nezapsalo: `$plain`, a když pro tenhle tah odešel nový pokus, `UNCHANGED` se
     * {@see self::SAID} (bez výzvy posílat něco dalšího). Žádost je tah: další volání v něm nic nepošle.
     */
    public static function after(string $plain, string $paperId, ToolRun $run): string
    {
        return RenderPaperPdf::retryFailed($run->turn->companyId, $paperId, $run->turn->id) ? DraftPaperTool::UNCHANGED.self::SAID : $plain;
    }
}
