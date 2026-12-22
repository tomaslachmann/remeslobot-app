<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\InvalidIdentifier;

/**
 * Adresa parťáka (CONTEXT: Adresa parťáka) a firma, které patří: `{slug}@{doména}`, doména z `email.inbound.domain`.
 * Slug je v databázi u firmy a je jedinečný, takže adresu má každá firma od založení a dvě firmy ji sdílet nemůžou.
 * Firmu hledá úzká funkce `storefront_company_id`, stejná jako u výlohy ({@see PublicStorefront::companyId()}).
 *
 * Slug se dnes po založení firmy nemění; až ho půjde změnit, musí stará adresa dál vést do téže firmy.
 */
final class AssistantAddresses
{
    /** Firma, které patří adresa parťáka; cizí, neznámá nebo neplatná adresa vrátí `null`. */
    public function companyFor(string $address): ?string
    {
        $domain = config('email.inbound.domain');
        try {
            $email = new EmailType()->normalize($address);
        } catch (InvalidIdentifier) {
            return null;
        }
        $at = (int) strrpos($email, '@');
        if (! is_string($domain) || $domain === '' || substr($email, $at + 1) !== mb_strtolower($domain)) {
            return null;
        }

        return PublicStorefront::companyId(substr($email, 0, $at));
    }
}
