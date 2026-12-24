<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\AggregateLookup;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Documents\Customer\DocumentCustomer;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Documents\Document;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Person;

/**
 * Strany dokladu zafixované při vystavení (ADR 0003 a 0039): dodavatel z údajů firmy a odběratel (CONTEXT:
 * Odběratel) ze zákazníka dokladu. Pozdější změna firmy ani zákazníka vystavený doklad nezmění. Snapshot je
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
     * Údaj o zápisu v rejstříku (§ 435 OZ, #1454) je hotová věta k tisku; bez něj se doklad vystaví (`null`).
     * Když chybí, upozorní na to karta vystavení; u faktury vystavené dohodou věta souhlasu (`IssueInvoiceCommand::unseenNote()`).
     *
     * @param  array{number: string, iban: string}|null  $bankAccount
     * @return array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}, registry_entry: string|null, bank_account: array{number: string, iban: string}|null}
     */
    public static function supplier(Company $company, ?array $bankAccount): array
    {
        return [
            'name' => $company->name,
            'ico' => $company->ico,
            'dic' => $company->dic,
            'vat_payer' => $company->vat_payer,
            'address' => self::address(new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country)),
            'registry_entry' => $company->registry_entry,
            'bank_account' => $bankAccount,
        ];
    }

    /**
     * Zákazník dokladu `$document` ({@see DocumentCustomer}) ve firmě z kontextu s fakturačními údaji (CONTEXT: Fakturační údaje člověka), jak je
     * má v okamžiku vystavení. Jméno odběratele je fakturační název (obchodní firma, na kterou si zákazník nechá
     * fakturovat); bez něj jméno člověka (`display_name`), které u OSVČ i u firmy jako člověka sedí.
     *
     * Oprava dokladu vymazaného zákazníka (dobropis, #297) má odběratele ze zapečetěného snímku opravovaného dokladu:
     * ten je neměnný a na opravě musí být týž, kdežto člověk už údaje nemá a nic se mu nevrací.
     *
     * @return array{person_id: string, name: string|null, ico: string|null, dic: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}}
     */
    public static function buyer(Document $document): array
    {
        if ($document->original_document_id === null || ! ErasedCustomerDocuments::includes($document)) {
            return self::person(AggregateLookup::find(Person::class, DocumentCustomer::of($document)));
        }
        /** @var array{person_id: string, name: string|null, ico: string|null, dic: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}} $sealed snímek téže metody z vystavení opravovaného dokladu */
        $sealed = AggregateLookup::find(Document::class, $document->original_document_id)->buyer_snapshot;

        return $sealed;
    }

    /**
     * Člověk `$person` jako strana tištěného dokumentu s fakturačními údaji, jak je má teď: odběratel dokladu
     * ({@see self::buyer()}), zákazník předávacího protokolu (#1952).
     *
     * @return array{person_id: string, name: string|null, ico: string|null, dic: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}}
     */
    public static function person(Person $person): array
    {
        $billing = BillingDetails::of($person);

        return [
            'person_id' => $person->id,
            'name' => $billing->name ?? $person->display_name,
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
