<?php

namespace App\Domain\People\Groups;

use App\Domain\Company\Company;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;

/**
 * Do které skupiny člověk patří (CONTEXT: Skupina, #260 část b2): stálý zákazník má aspoň dvě zaplacené zakázky,
 * ostatní zákazníci jsou noví. Skupiny jsou jen zákaznické: člověk bez role zákazník (účetní, dodavatel, kolega)
 * do žádné nepatří (review #1421 S1). Zaplacená je zakázka, jejíž vystavené doklady jsou všechny uhrazené
 * ({@see BillingState::ofJob()}); řemeslník skupinu neudržuje, kód ji počítá z dokladů a plateb, všech zakázek
 * naráz ({@see DocumentBilling::ofJobs()}). Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
 *
 * Výklad: CONTEXT říká „stálý zákazník (aspoň dvě zaplacené zakázky), nebo nový zákazník“; nový je tu každý
 * zákazník, který stálý není (i zákazník s jednou zaplacenou zakázkou).
 */
final class PersonGroups
{
    /** Kolik zaplacených zakázek dělá ze zákazníka stálého (CONTEXT: Skupina). */
    public const int REGULAR_PAID_JOBS = 2;

    /** @return list<PersonGroup> */
    public static function of(Person $person): array
    {
        return self::ofAll([$person])[$person->id];
    }

    /**
     * Skupiny lidí `$people` podle ID, zakázky i doklady všech načtené najednou.
     *
     * @param  list<Person>  $people
     * @return array<string, list<PersonGroup>>
     */
    public static function ofAll(array $people): array
    {
        $customers = array_filter($people, fn (Person $person): bool => $person->roles->contains(fn (RoleAssignment $role) => $role->role === PersonRole::Customer));
        /** @var array<string, string> $owners zákazník podle ID zakázky */
        $owners = $customers === [] ? [] : Job::query()->whereIn('customer_person_id', array_map(fn (Person $person): string => $person->id, $customers))->pluck('customer_person_id', 'id')->all();
        $states = $owners === [] ? [] : DocumentBilling::ofJobs(array_keys($owners), Company::current()->today());
        $paid = array_count_values(array_intersect_key($owners, array_filter($states, fn (BillingState $state) => $state === BillingState::Paid)));
        $groups = array_fill_keys(array_map(fn (Person $person): string => $person->id, $people), []);
        foreach ($customers as $person) {
            $groups[$person->id] = [($paid[$person->id] ?? 0) >= self::REGULAR_PAID_JOBS ? PersonGroup::Regular : PersonGroup::New];
        }

        return $groups;
    }
}
