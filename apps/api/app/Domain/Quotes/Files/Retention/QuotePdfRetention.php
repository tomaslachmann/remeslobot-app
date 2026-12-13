<?php

namespace App\Domain\Quotes\Files\Retention;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování PDF odeslané verze nabídky (#2008, #2009): PDF žije se zakázkou a maže se s ní a s jejími daty, žádná
 * zvláštní lhůta (rozhodnutí zakladatele 13. 12. 2026, „Jako zakázka“). Soubor je soubor zakázky nabídky a smaže ho
 * jen výmaz dat zakázky (#73, #296); jiná cesta k jeho výmazu neexistuje, takže třída sama nic nezdržuje. Odeslaná
 * verze je neměnná, ale nabídka není daňový doklad, takže se k ní neváže desetiletá lhůta dokladů.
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
        return true;
    }
}
