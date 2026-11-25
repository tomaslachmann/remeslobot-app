<?php

namespace App\Domain\Proposals\Commands\DetailsCard;

use App\Domain\Actions\Rejection;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Billing\BillingDetails;

/**
 * Údaje na kartě (review #1496 S4): jak karty zápisu údajů (fakturační údaje člověka, údaje firmy) píšou jméno,
 * sídlo, IČO a DIČ a co se mezi starými a novými údaji mění. Porovnání je {@see BillingDetails::changedFields()},
 * karty si ho nepočítají samy.
 */
final class DetailsCard
{
    /** Jak karta píše chybějící údaj ve změně „staré → nové“. */
    public const string NONE = 'nic';

    /**
     * Výčet údajů: „Stavby Lipová s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 08812349, DIČ CZ08812349“.
     *
     * @return list<string>
     */
    public static function parts(BillingDetails $details): array
    {
        $address = $details->address;

        return array_values(array_filter([
            $details->name,
            $address === null ? null : self::joined([$address->street, $address->buildingNumber], ' '),
            $address === null ? null : self::joined([$address->postalCode, $address->city], ' '),
            $address?->country,
            $details->ico === null ? null : "IČO {$details->ico}",
            $details->dic === null ? null : "DIČ {$details->dic}",
        ], fn (?string $part) => $part !== null && $part !== ''));
    }

    /**
     * Pole, která se změnou smažou (byla a nebudou).
     *
     * @return list<string> z {@see BillingDetails::FIELDS}
     */
    public static function cleared(BillingDetails $before, BillingDetails $after): array
    {
        $values = self::values($after);

        return array_values(array_filter($after->changedFields($before), fn (string $field) => $values[$field] === null));
    }

    /**
     * Každý změněný údaj jako „sídlo: Dlouhá 12, 11000 Praha, CZ → Krátká 3, 11000 Praha, CZ“; co se nemění, chybí.
     *
     * @param  array<string, string>  $labels  jméno pole na kartě podle {@see BillingDetails::FIELDS}
     * @return list<string>
     */
    public static function changes(BillingDetails $before, BillingDetails $after, array $labels): array
    {
        $old = self::values($before);
        $new = self::values($after);

        return array_map(fn (string $field) => self::change($labels[$field], $old[$field], $new[$field]), $after->changedFields($before));
    }

    /** „IČO: 08812349 → 27074358“, chybějící údaj jako {@see self::NONE}. */
    public static function change(string $label, ?string $old, ?string $new): string
    {
        return sprintf('%s: %s → %s', $label, $old ?? self::NONE, $new ?? self::NONE);
    }

    /**
     * Položka vstupu karty: text, nebo `null`.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`
     */
    public static function text(array $input, string $field): ?string
    {
        return is_string($input[$field]) || $input[$field] === null
            ? $input[$field]
            : throw new Rejection('invalid_payload', "Pole {$field} musí být text, nebo null.");
    }

    /** @return array{name: string|null, address: string|null, ico: string|null, dic: string|null} */
    private static function values(BillingDetails $details): array
    {
        return ['name' => $details->name, 'address' => self::address($details->address), 'ico' => $details->ico, 'dic' => $details->dic];
    }

    private static function address(?BusinessAddress $address): ?string
    {
        return $address === null ? null : implode(', ', array_filter([
            self::joined([$address->street, $address->buildingNumber], ' '),
            self::joined([$address->postalCode, $address->city], ' '),
            $address->country,
        ], fn (?string $part) => $part !== null && $part !== ''));
    }

    /** @param  list<string|null>  $parts */
    private static function joined(array $parts, string $glue): string
    {
        return implode($glue, array_filter($parts, fn (?string $part) => $part !== null));
    }
}
