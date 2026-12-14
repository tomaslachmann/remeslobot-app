<?php

namespace App\Domain\Rooms\Channels\Email;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Předmět odchozího e-mailu (#2006): pevné znění s názvem firmy, ze které zpráva přichází, „Zpráva od firmy Hájek podlahy“.
 * Stejný pro zprávu parťáka i řemeslníka („Píšu sám“): kdo mluví, říká tělo zprávy, ne předmět. Nevzniká z textu zprávy,
 * ani od modelu. Vlákno („Re: …“) přijde s příjmem e-mailu (#242).
 */
final class EmailSubject
{
    /** Předmět, když firma nemá jméno. */
    public const string FALLBACK = 'Nová zpráva';

    /** Nejvyšší délka předmětu ve znacích: delší je v poštovním klientu useknutý. */
    public const int MAX_LENGTH = 120;

    private const string TEMPLATE = 'Zpráva od firmy %s';

    /** Předmět e-mailu firmy `$companyId`. */
    public static function of(string $companyId): string
    {
        $name = CompanyContext::run($companyId, fn (): string => Company::current()->name);
        // Hlavička e-mailu je jeden řádek: řídicí a formátovací znaky (zalomení, obrácení směru, nulová šířka) z názvu firmy
        // se změní na mezeru.
        $name = trim((string) preg_replace('/[\p{Cc}\p{Cf}\s]+/u', ' ', $name));
        if ($name === '') {
            return self::FALLBACK;
        }
        $subject = sprintf(self::TEMPLATE, $name);

        // Zkrácení na hranici znaku, ne bajtu.
        return mb_strlen($subject) <= self::MAX_LENGTH ? $subject : rtrim(mb_substr($subject, 0, self::MAX_LENGTH - 1)).'…';
    }
}
