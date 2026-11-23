<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\AggregateLookup;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Person;

/**
 * Strany dokladu zafixované při vystavení (ADR 0003 a 0039): dodavatel z údajů firmy a odběratel (CONTEXT:
 * Odběratel) ze zákazníka zakázky. Pozdější změna firmy ani zákazníka vystavený doklad nezmění. Snapshot je
 * osobní údaj: patří jen do dokladu, ne do logu událostí.
 *
 * Obě strany mají stejný tvar jména, IČO, DIČ a adresy po částech; chybějící údaj je `null`. Povinné údaje stran
 * hlídá vystavení ({@see RequiredDetails}).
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
            'address' => self::address(new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country)),
            'bank_account' => $bankAccount,
        ];
    }

    /**
     * Zákazník zakázky `$jobId` ve firmě z kontextu s fakturačními údaji (CONTEXT: Fakturační údaje člověka), jak je
     * má v okamžiku vystavení. Jméno odběratele je jméno člověka (`display_name`): u OSVČ i u firmy jako člověka sedí.
     *
     * TODO(#48): zákazník jako osoba, který si nechá fakturovat na svou firmu s jiným názvem, potřebuje fakturační
     * název (obchodní firmu). Přijde s krokem 4 (doptání Báry a ARES); potvrdí účetní (#487).
     *
     * @return array{person_id: string, name: string|null, ico: string|null, dic: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}}
     */
    public static function buyer(string $jobId): array
    {
        $person = AggregateLookup::find(Person::class, JobCustomer::of($jobId));
        $billing = BillingDetails::of($person);

        return [
            'person_id' => $person->id,
            'name' => $person->display_name,
            'ico' => $billing->ico,
            'dic' => $billing->dic,
            'address' => self::address($billing->address),
        ];
    }

    /**
     * Adresa strany po částech; bez adresy jsou všechny části `null`.
     *
     * @return array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}
     */
    private static function address(?BusinessAddress $address): array
    {
        return [
            'street' => $address?->street,
            'building_number' => $address?->buildingNumber,
            'city' => $address?->city,
            'postal_code' => $address?->postalCode,
            'country' => $address?->country,
        ];
    }
}
