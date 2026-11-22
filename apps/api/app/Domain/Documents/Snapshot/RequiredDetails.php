<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\Rejection;

/**
 * Povinné údaje stran pro vystavení (#48, rozhodnutí orchestrátora 22. 11. 2026): doklad nejde vystavit bez
 * jména, sídla a IČO dodavatele, u plátce DPH ani bez jeho DIČ, a bez jména odběratele. Každý chybějící údaj má
 * vlastní kód, aby se parťák uměl doptat; v `data.missing` jsou všechny chybějící najednou.
 *
 * Sídlo je úplné s číslem domu, obcí, PSČ a státem. Ulice povinná není: obec bez ulic ji nemá.
 *
 * TODO(#48): u přenesené daňové povinnosti (§ 92e) doklad musí uvádět DIČ odběratele. Odmítnutí bez něj čeká na
 * rozhodnutí o fakturačních údajích zákazníka (adresa, IČO, DIČ): dnes je zákazník v datech nemá.
 */
final class RequiredDetails
{
    private const array REASONS = [
        'supplier_name_missing' => 'Doklad nejde vystavit: v údajích firmy chybí jméno.',
        'supplier_address_missing' => 'Doklad nejde vystavit: v údajích firmy chybí úplné sídlo (číslo domu, obec, PSČ a stát).',
        'supplier_ico_missing' => 'Doklad nejde vystavit: v údajích firmy chybí IČO.',
        'supplier_vat_id_missing' => 'Doklad nejde vystavit: plátce DPH potřebuje na dokladu DIČ a v údajích firmy chybí.',
        'buyer_name_missing' => 'Doklad nejde vystavit: zákazník zakázky nemá jméno.',
    ];

    /**
     * @param  array{name: string, ico: string|null, dic: string|null, vat_payer: bool, address: array<string, string|null>}  $supplier  {@see Parties::supplier()}
     * @param  array{name: string|null}  $buyer  {@see Parties::buyer()}
     *
     * @throws Rejection první chybějící údaj z {@see self::REASONS}
     */
    public static function check(array $supplier, array $buyer): void
    {
        $address = $supplier['address'];
        $missing = array_keys(array_filter([
            'supplier_name_missing' => self::blank($supplier['name']),
            'supplier_address_missing' => self::blank($address['building_number'] ?? null) || self::blank($address['city'] ?? null)
                || self::blank($address['postal_code'] ?? null) || self::blank($address['country'] ?? null),
            'supplier_ico_missing' => self::blank($supplier['ico']),
            'supplier_vat_id_missing' => $supplier['vat_payer'] && self::blank($supplier['dic']),
            'buyer_name_missing' => self::blank($buyer['name']),
        ]));
        if ($missing !== []) {
            throw new Rejection($missing[0], self::REASONS[$missing[0]], ['missing' => $missing]);
        }
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
