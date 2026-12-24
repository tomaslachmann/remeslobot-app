<?php

namespace App\Domain\Quotes\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;
use App\Domain\Quotes\Pdf\QuoteRenders;
use App\Domain\Quotes\QuoteBasis;
use Illuminate\Support\Facades\DB;

/**
 * Uchování PDF odeslané verze nabídky (#2008, #2009): PDF žije se zakázkou a maže se s ní a s jejími daty, žádná
 * zvláštní lhůta (rozhodnutí zakladatele 13. 12. 2026, „Jako zakázka“). Soubor je soubor zakázky nabídky a smaže ho
 * jen výmaz dat zakázky (#73, #296); jiná cesta k jeho výmazu neexistuje, takže třída sama nic nezdržuje. Odeslaná
 * verze je neměnná, ale nabídka není daňový doklad, takže se k ní neváže desetiletá lhůta dokladů.
 *
 * Soubor, na který ukazuje řádek `quote_renders`, smazat nejde: drží ho cizí klíč, proto ho `Files::delete` odmítne
 * srozumitelně jako ostatní retenční odmítnutí. Výmaz zákazníka smaže napřed řádek ({@see QuoteRenders::erase()});
 * řádek verze, která je podkladem ({@see QuoteBasis}: přijatá, u zakázky s vystaveným dokladem bez přijaté
 * nabídky poslední odeslaná), zůstane a s ním i její PDF (rozhodnutí zakladatele 23. a 24. 12. 2026).
 */
final class QuotePdfRetention implements RetentionClass
{
    public const string NAME = 'quote';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return ! DB::table('quote_renders')->where('file_id', $fileId)->exists();
    }
}
