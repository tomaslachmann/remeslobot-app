<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Person;

/**
 * Strany dokladu zafixované při vystavení (ADR 0003 a 0039): dodavatel z údajů firmy a odběratel (CONTEXT:
 * Odběratel) ze zákazníka zakázky. Pozdější změna firmy ani zákazníka vystavený doklad nezmění. Snapshot je
 * osobní údaj: patří jen do dokladu, ne do logu událostí.
 *
 * TODO(#48): vystavení odmítne doklad bez jména, sídla a IČO dodavatele a bez jména odběratele; další údaje
 * odběratele (adresa, DIČ u plátce) určí návrh faktury z diktátu podle zákona o DPH (rozhodnutí orchestrátora
 * 22. 11. 2026 v #48). Do té doby snapshot bere, co firma a zákazník mají, a nic neodmítá.
 */
final class Parties
{
    /**
     * Údaje firmy pro doklady (CONTEXT: Údaje firmy), jak je firma v okamžiku vystavení má, s bankovním účtem
     * dokladu `$bankAccount` (`null` bez účtu). Účet vybírají platební podmínky obsahu dokladu (`PaymentTerms`),
     * takže je v otisku náhledu i v podpisu vystavení; ve snapshotu je i v pečeti dokladu.
     *
     * @param  array{number: string, iban: string}|null  $bankAccount
     * @return array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}, bank_account: array{number: string, iban: string}|null}
     */
    public static function supplier(Company $company, ?array $bankAccount): array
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
            'bank_account' => $bankAccount,
        ];
    }

    /**
     * Zákazník zakázky `$jobId` ve firmě z kontextu. Víc než jméno o něm zatím nevíme.
     *
     * @return array{person_id: string, name: string|null}
     */
    public static function buyer(string $jobId): array
    {
        $person = AggregateLookup::find(Person::class, JobCustomer::of($jobId));

        return ['person_id' => $person->id, 'name' => $person->display_name];
    }
}
