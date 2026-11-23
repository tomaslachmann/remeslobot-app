<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatModes\VatModes;

/**
 * Povinné údaje stran pro vystavení (#48, rozhodnutí orchestrátora 22. 11. 2026): doklad nejde vystavit bez
 * jména, sídla a IČO dodavatele, u plátce DPH ani bez jeho DIČ, a bez jména odběratele. Doklad s položkou, u níž
 * daň odvede odběratel (přenesení daňové povinnosti, § 92e), nejde vystavit bez DIČ odběratele (rozhodnutí
 * orchestrátora 23. 11. 2026 v #48). Každý chybějící údaj má vlastní kód, aby se parťák uměl doptat; v
 * `data.missing` jsou všechny chybějící najednou.
 *
 * Sídlo je úplné s číslem domu, obcí, PSČ a státem. Ulice povinná není: obec bez ulic ji nemá.
 *
 * DIČ odběratele je z jeho fakturačních údajů ({@see Parties::buyer()}).
 *
 * TODO(#487): adresu odběratele u úplného daňového dokladu plátce (§ 29 ZDPH) vystavení zatím nevyžaduje; co zákon
 * chce u plného a zjednodušeného dokladu, ověří účetní.
 */
final class RequiredDetails
{
    private const array REASONS = [
        'supplier_name_missing' => 'Doklad nejde vystavit: v údajích firmy chybí jméno.',
        'supplier_address_missing' => 'Doklad nejde vystavit: v údajích firmy chybí úplné sídlo (číslo domu, obec, PSČ a stát).',
        'supplier_ico_missing' => 'Doklad nejde vystavit: v údajích firmy chybí IČO.',
        'supplier_vat_id_missing' => 'Doklad nejde vystavit: plátce DPH potřebuje na dokladu DIČ a v údajích firmy chybí.',
        'buyer_name_missing' => 'Doklad nejde vystavit: zákazník zakázky nemá jméno.',
        'buyer_vat_id_missing' => 'Doklad nejde vystavit: při přenesení daňové povinnosti musí být na dokladu DIČ zákazníka a to chybí.',
    ];

    /**
     * @param  array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array<string, string|null>}  $supplier  {@see Parties::supplier()}
     * @param  array{name: string|null, dic: string|null}  $buyer  {@see Parties::buyer()}
     * @param  list<array{vat_mode: string}>  $lines  položky dokladu: režim DPH určí, zda doklad potřebuje DIČ odběratele
     *
     * @throws Rejection první chybějící údaj z {@see self::REASONS}
     */
    public static function check(array $supplier, array $buyer, array $lines): void
    {
        $modes = VatModes::registered();
        $customerOwesVat = array_filter($lines, fn (array $line) => $modes->get($line['vat_mode'])->customerOwesVat()) !== [];
        $address = $supplier['address'];
        $missing = array_keys(array_filter([
            'supplier_name_missing' => self::blank($supplier['name']),
            'supplier_address_missing' => self::blank($address['building_number'] ?? null) || self::blank($address['city'] ?? null)
                || self::blank($address['postal_code'] ?? null) || self::blank($address['country'] ?? null),
            'supplier_ico_missing' => self::blank($supplier['ico']),
            'supplier_vat_id_missing' => $supplier['vat_payer'] && self::blank($supplier['dic']),
            'buyer_name_missing' => self::blank($buyer['name']),
            'buyer_vat_id_missing' => $customerOwesVat && self::blank($buyer['dic']),
        ]));
        if ($missing !== []) {
            throw new Rejection($missing[0], self::REASONS[$missing[0]], ['missing' => $missing]);
        }
    }

    private static function blank(?string $value): bool
    {
        // Bílé znaky i Unicode mezery (NBSP z registru nebo diktátu): třída znaků, ne zpracování jazyka.
        return $value === null || preg_match('/^[\s\p{Z}]*$/u', $value) === 1;
    }
}
