<?php

namespace App\Domain\Documents\Printing;

use App\Domain\Documents\Snapshot\CountryName;
use App\Domain\Documents\Snapshot\Parties;
use App\Domain\Jobs\Job;
use App\Domain\People\Person;

/**
 * Strana tištěného dokladu ze snímku vystavení: dodavatel i odběratel mají ve snímku stejný tvar ({@see Parties}).
 * Adresa je na dvou řádcích jako v designu (sekce 19): ulice s číslem a PSČ s obcí. Obec bez ulic má na prvním
 * řádku obec s číslem domu. Stát se tiskne jen u zahraniční adresy.
 */
final class PrintedParty
{
    /** Stát adresy, který se na tuzemském dokladu neuvádí. */
    private const string HOME_COUNTRY = 'CZ';

    /**
     * @param  array<string, mixed>  $snapshot  strana ze snímku vystaveného dokladu
     * @return array{name: string, street: string, city: string, country: string|null, ico: string|null, dic: string|null}
     */
    public static function of(array $snapshot): array
    {
        $address = is_array($snapshot['address'] ?? null) ? $snapshot['address'] : [];
        $part = fn (string $key): string => is_string($address[$key] ?? null) ? $address[$key] : '';
        $country = $part('country');

        return [
            'name' => self::text($snapshot['name'] ?? null) ?? '',
            'street' => trim(($part('street') !== '' ? $part('street') : $part('city')).' '.$part('building_number')),
            'city' => trim(self::postalCode($part('postal_code'), $country).' '.$part('city')),
            'country' => $country === '' || $country === self::HOME_COUNTRY ? null : CountryName::of($country),
            'ico' => self::text($snapshot['ico'] ?? null),
            'dic' => self::text($snapshot['dic'] ?? null),
        ];
    }

    /**
     * Člověk jako strana tištěného dokumentu ({@see Parties::person()}); bez fakturačního názvu i jména ho ukáže kontakt.
     * Společné pro předávací protokol (#1952) a nabídku (#1457).
     *
     * @return array{name: string, street: string, city: string, country: string|null, ico: string|null, dic: string|null}
     */
    public static function ofPerson(Person $person): array
    {
        $party = self::of(Parties::person($person));
        $party['name'] = $party['name'] !== '' ? $party['name'] : ($person->shownName() ?? '');

        return $party;
    }

    /**
     * Zákazník zakázky `$job` jako strana tištěného dokumentu ({@see self::ofPerson()}), nebo `null`, když ho
     * zakázka nemá k přečtení. Společné pro předávací protokol a nabídku; volá se v kontextu firmy.
     *
     * @return array{name: string, street: string, city: string, country: string|null, ico: string|null, dic: string|null}|null
     */
    public static function ofJobCustomer(Job $job): ?array
    {
        $customer = Person::query()->with('identifiers')->find($job->customer_person_id);

        return $customer instanceof Person ? self::ofPerson($customer) : null;
    }

    /** České PSČ se píše „110 00“ s nezlomitelnou mezerou (strukturovaný identifikátor); zahraniční zůstane, jak je. */
    private static function postalCode(string $code, string $country): string
    {
        return ($country === self::HOME_COUNTRY || $country === '') && strlen($code) === 5 && ctype_digit($code)
            ? substr($code, 0, 3).Typeset::SPACE.substr($code, 3)
            : $code;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
