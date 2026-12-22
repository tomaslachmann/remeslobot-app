<?php

namespace App\Domain\People\Billing;

use App\Domain\Actions\Rejection;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\InvalidVatId;
use App\Domain\BusinessRegister\VatId;
use App\Domain\People\Person;
use App\Support\Text\Blank;

/**
 * Fakturační údaje člověka (CONTEXT: Fakturační údaje člověka): fakturační název, adresa po částech jako sídlo firmy,
 * IČO a DIČ, u osoby i u firmy. Každý údaj může chybět. IČO, DIČ a stát se kontrolují stejně jako
 * u údajů firmy ({@see Ico}, {@see VatId}, {@see BusinessAddress::COUNTRY_PATTERN}).
 *
 * U OSVČ i soukromé osoby jsou to osobní údaje (ADR 0040): do událostí a logu patří jen názvy polí.
 */
final readonly class BillingDetails
{
    /** Názvy polí, jak je nese událost změny. */
    public const array FIELDS = ['name', 'address', 'ico', 'dic'];

    private function __construct(
        /** Fakturační název (obchodní firma), na který se fakturuje; bez něj doklad nese jméno člověka. */
        public ?string $name,
        public ?BusinessAddress $address,
        public ?string $ico,
        public ?string $dic,
    ) {}

    /**
     * Údaje, jak je někdo řekl: IČO s kontrolní číslicí, DIČ a stát v adrese tvarem. Název a části adresy se ořežou
     * o okrajové mezery ({@see Blank}), prázdné (i jen z mezer) jsou `null` a adresa bez jediné části je jako žádná.
     *
     * @throws InvalidIco
     * @throws InvalidVatId
     * @throws Rejection `invalid_country`
     */
    public static function told(?string $name, ?BusinessAddress $address, ?string $ico, ?string $dic): self
    {
        $address = $address === null ? null : new BusinessAddress(
            Blank::trimToNull($address->street), Blank::trimToNull($address->buildingNumber), Blank::trimToNull($address->city),
            Blank::trimToNull($address->postalCode), Blank::trimToNull($address->country),
        );
        if ($address?->country !== null && preg_match(BusinessAddress::COUNTRY_PATTERN, $address->country) !== 1) {
            throw new Rejection('invalid_country', 'Stát v adrese není dvoupísmenný kód ISO 3166-1 (CZ).');
        }

        return new self(Blank::trimToNull($name), self::address($address), $ico === null ? null : Ico::parse($ico)->value, $dic === null ? null : VatId::parse($dic)->value);
    }

    /** Údaje uložené u člověka. */
    public static function of(Person $person): self
    {
        return new self(
            $person->billing_name,
            self::address(new BusinessAddress($person->billing_street, $person->billing_building_number, $person->billing_city, $person->billing_postal_code, $person->billing_country)),
            $person->ico,
            $person->dic,
        );
    }

    /**
     * Údaje v zápisu pro čtení; `null`, když člověk žádné nemá. Adresa po částech, chybějící část je `null`.
     *
     * @return array{name: string|null, address: array{street: string|null, building_number: string|null, city: string|null, postal_code: string|null, country: string|null}|null, ico: string|null, dic: string|null}|null
     */
    public function shown(): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        return [
            'name' => $this->name,
            'address' => $this->address === null ? null : [
                'street' => $this->address->street,
                'building_number' => $this->address->buildingNumber,
                'city' => $this->address->city,
                'postal_code' => $this->address->postalCode,
                'country' => $this->address->country,
            ],
            'ico' => $this->ico,
            'dic' => $this->dic,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->name === null && $this->address === null && $this->ico === null && $this->dic === null;
    }

    /**
     * Pole, ve kterých se údaje liší od `$other`.
     *
     * @return list<string> z {@see self::FIELDS}
     */
    public function changedFields(self $other): array
    {
        $mine = $this->values();
        $theirs = $other->values();

        return array_values(array_filter(self::FIELDS, fn (string $field) => $mine[$field] !== $theirs[$field]));
    }

    /**
     * Mění tyto údaje IČO člověka (i nic → IČO a IČO → nic)? Taková změna chce potvrzení Face ID nebo kódem telefonu
     * (#1572, zakladatel 25. 11. 2026: „Face ID při změně IČO“); název, adresa ani DIČ ne. IČO je tu už v jednom tvaru,
     * takže totéž IČO zapsané s mezerami změna není.
     */
    public function changesIcoOf(Person $person): bool
    {
        return $this->ico !== $person->ico;
    }

    /** Uloží údaje do sloupců člověka, chybějící vyprázdní; ukládá volající. */
    public function applyTo(Person $person): void
    {
        $person->fill([
            'billing_name' => $this->name,
            'billing_street' => $this->address?->street,
            'billing_building_number' => $this->address?->buildingNumber,
            'billing_city' => $this->address?->city,
            'billing_postal_code' => $this->address?->postalCode,
            'billing_country' => $this->address?->country,
            'ico' => $this->ico,
            'dic' => $this->dic,
        ]);
    }

    /**
     * Hodnoty polí k přesnému porovnání; adresa po částech, ať „01100“ a „1100“ nejsou totéž.
     *
     * @return array{name: string|null, address: list<string|null>|null, ico: string|null, dic: string|null}
     */
    private function values(): array
    {
        return ['name' => $this->name, 'address' => $this->address === null ? null : self::parts($this->address), 'ico' => $this->ico, 'dic' => $this->dic];
    }

    /** @return list<string|null> */
    private static function parts(BusinessAddress $address): array
    {
        return [$address->street, $address->buildingNumber, $address->city, $address->postalCode, $address->country];
    }

    private static function address(?BusinessAddress $address): ?BusinessAddress
    {
        return $address === null || array_filter(self::parts($address), fn (?string $part) => $part !== null) === [] ? null : $address;
    }
}
