<?php

namespace App\Domain\People\Groups;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;

/**
 * Do které skupiny člověk patří (CONTEXT: Skupina, #260 část b2): stálý zákazník má aspoň dvě zaplacené zakázky,
 * ostatní jsou noví zákazníci. Zaplacená je zakázka, jejíž vystavené doklady jsou všechny uhrazené
 * ({@see BillingState::ofJob()}); řemeslník skupinu neudržuje, kód ji počítá z dokladů a plateb. Čte ve firmě
 * z `CompanyContext::run()` volajícího (RLS).
 *
 * Výklad: CONTEXT říká „stálý zákazník (aspoň dvě zaplacené zakázky), nebo nový zákazník“; nový je tu každý, kdo
 * stálý není (i zákazník s jednou zaplacenou zakázkou).
 */
final class PersonGroups
{
    /** Kolik zaplacených zakázek dělá ze zákazníka stálého (CONTEXT: Skupina). */
    public const int REGULAR_PAID_JOBS = 2;

    /** @return list<PersonGroup> */
    public static function of(Person $person): array
    {
        $today = Company::current()->today();
        $paid = 0;
        foreach (Job::query()->where('customer_person_id', $person->id)->get(['id']) as $job) {
            if (DocumentBilling::ofJob($job->id, $today) === BillingState::Paid && ++$paid >= self::REGULAR_PAID_JOBS) {
                return [PersonGroup::Regular];
            }
        }

        return [PersonGroup::New];
    }
}
