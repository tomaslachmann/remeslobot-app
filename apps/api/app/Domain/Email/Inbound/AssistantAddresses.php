<?php

namespace App\Domain\Email\Inbound;

use App\Domain\Company\Company;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Email\Inbound\Providers\InboundEmailProvider;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Support\Tenancy\CompanyContext;

/**
 * Adresa parťáka (CONTEXT: Adresa parťáka) a firma, které patří: `{slug}@{doména}`, doména z `email.inbound.domain`.
 * Slug je v databázi u firmy a je jedinečný, takže adresu má každá firma od založení a dvě firmy ji sdílet nemůžou.
 * Firmu hledá úzká funkce `storefront_company_id`, stejná jako u výlohy ({@see PublicStorefront::companyId()}).
 *
 * Slug se dnes po založení firmy nemění; až ho půjde změnit, musí stará adresa dál vést do téže firmy.
 */
final readonly class AssistantAddresses
{
    public function __construct(private IdentifierTypes $types, private InboundEmailProvider $provider) {}

    /**
     * Adresa parťáka firmy pro hlavičku `Reply-To` odchozího e-mailu: odpověď zákazníka pak přijde příjmem do místnosti
     * téže firmy. `null`, když poskytovatel v tomto prostředí nepřijímá ({@see InboundEmailProvider::receives()}), není
     * nastavená doména nebo firma neexistuje; e-mail pak odejde bez `Reply-To` jako dosud.
     */
    public function replyTo(string $companyId): ?string
    {
        $domain = config('email.inbound.domain');
        if (! $this->provider->receives() || ! is_string($domain) || $domain === '') {
            return null;
        }
        $slug = CompanyContext::run($companyId, fn () => Company::query()->whereKey($companyId)->value('slug'));

        return is_string($slug) && $slug !== '' ? $slug.'@'.mb_strtolower($domain) : null;
    }

    /** Firma, které patří adresa parťáka; cizí, neznámá nebo neplatná adresa vrátí `null`. */
    public function companyFor(string $address): ?string
    {
        $domain = config('email.inbound.domain');
        try {
            $email = $this->types->identify('email', $address)->value;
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
