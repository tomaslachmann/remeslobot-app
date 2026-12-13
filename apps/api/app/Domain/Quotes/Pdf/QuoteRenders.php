<?php

namespace App\Domain\Quotes\Pdf;

use Illuminate\Support\Facades\DB;

/**
 * Čtení záznamů renderu PDF odeslaných verzí nabídky (#2008; vzor `RenderedHandoverPdf::ready()`): jediné místo,
 * které zná tabulku `quote_renders` mimo zápis akcí. Volá se v kontextu firmy.
 */
final class QuoteRenders
{
    /** Má verze hotový render? */
    public static function exists(string $revisionId): bool
    {
        return DB::table('quote_renders')->where('revision_id', $revisionId)->exists();
    }
}
