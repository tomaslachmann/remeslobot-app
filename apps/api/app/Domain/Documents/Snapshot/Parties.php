<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;

/**
 * Strany dokladu zafixované při vystavení (ADR 0003 a 0039): dodavatel z údajů firmy a odběratel (CONTEXT:
 * Odběratel) ze zákazníka zakázky. Pozdější změna firmy ani zákazníka vystavený doklad nezmění. Snapshot je
 * osobní údaj: patří jen do dokladu, ne do logu událostí.
 *
 * Povinné údaje stran hlídá vystavení ({@see RequiredDetails}). TODO(#48): adresu, IČO a DIČ odběratele zákazník
 * v datech nemá (rozhodnutí zakladatele o fakturačních údajích zákazníka je v #48). Bez DIČ odběratele se doklad
 * s přenesením daňové povinnosti (§ 92e) odmítne; pravidlo platí už teď a propustí ho, až tu DIČ bude.
 */
final class Parties
{
    /**
     * Údaje firmy pro doklady (CONTEXT: Údaje firmy), jak je firma v okamžiku vystavení má, s výchozím bankovním
     * účtem (`null`, dokud firma žádný nemá). Účet je ve snapshotu, a tak i v pečeti dokladu.
     *
     * TODO(#271): jiný účet u jedné faktury (diktátem nebo na kartě) a odmítnutí bezhotovostního dokladu bez účtu
     * přijdou se splatností a způsobem platby ve snapshotu vystavení. Zvolený účet (IBAN) pak musí být v obsahu
     * dokladu, v otisku náhledu (`DocumentContent::digest()`) a tím i v `IssueDocument::signedMessage()`: dnes se
     * výchozí účet čte až při vystavení, takže jeho změnu mezi náhledem a vystavením podpis nechytí.
     *
     * @return array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}, bank_account: array{number: string, iban: string}|null}
     */
    public static function supplier(Company $company): array
    {
        return [
            'name' => $company->name,
            'ico' => $company->ico,
            'dic' => $company->dic,
            'vat_payer' => $company->vat_payer,
            'address' => [
                'street' => $company->address_street,
                'building_number' => $company->address_building_number,
                'city' => $company->address_city,
                'postal_code' => $company->address_postal_code,
                'country' => $company->address_country,
            ],
            'bank_account' => BankAccount::defaultAccount()?->snapshot(),
        ];
    }

    /**
     * Zákazník zakázky `$jobId` ve firmě z kontextu. Víc než jméno o něm zatím nevíme (TODO(#48) výše).
     *
     * @return array{person_id: string, name: string|null}
     */
    public static function buyer(string $jobId): array
    {
        $person = AggregateLookup::find(Person::class, JobCustomer::of($jobId));

        return ['person_id' => $person->id, 'name' => $person->display_name];
    }
}
