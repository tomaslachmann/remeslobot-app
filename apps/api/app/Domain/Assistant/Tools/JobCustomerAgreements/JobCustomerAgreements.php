<?php

namespace App\Domain\Assistant\Tools\JobCustomerAgreements;

use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Domain\Rules\RuleTarget;
use Carbon\CarbonImmutable;

/**
 * Volné dohody s řemeslníkem ({@see FreeKind}), které platí pro zákazníka zakázky a pro zakázku samu, nebo pro zákazníka bez zakázky
 * ({@see DossierAgreements}, {@see RuleTarget::forCustomer()}), jako blok pro výsledek nástroje: nástroj, kterému chybí hodnota, je vrátí modelu
 * a ten z nich hodnotu vyčte, nebo pošle tu, kterou mu nástroj nabídne (platnost nabídky #1529, podmínky faktury
 * #1876). Jen volné dohody: výchozí dohody firmy (autonomie, #1791) by jinak platily u každého zákazníka a nástroj by
 * se ptal vždycky (review #1877 S1). Výběr je podle druhu, kód dohodu nečte ani nevykládá (ADR 0041). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class JobCustomerAgreements
{
    public function __construct(private DossierAgreements $agreements) {}

    /**
     * Blok dohod k okamžiku `$at` v pásmu firmy pro zákazníka zakázky a zakázku samu, nebo pro zákazníka `$owner` bez
     * zakázky (doklad na člověka, #1880: dohody zákazníka a firmy); `null`, když žádná neplatí.
     */
    public function of(Job|Person $owner, CarbonImmutable $at): ?string
    {
        $target = $owner instanceof Job ? RuleTarget::forCustomer(Person::query()->find($owner->customer_person_id), $owner->id) : RuleTarget::forCustomer($owner);

        return $this->target($target, $owner->company_id, $at);
    }

    private function target(RuleTarget $target, string $companyId, CarbonImmutable $at): ?string
    {
        return $this->agreements->of($target, $at, Company::query()->findOrFail($companyId)->timezone, [FreeKind::NAME]);
    }
}
