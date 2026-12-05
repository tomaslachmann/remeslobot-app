<?php

namespace App\Domain\Documents\Snapshot;

use App\Domain\Actions\Rejection;
use App\Domain\Documents\VatModes\VatModes;
use App\Support\Text\Blank;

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
    public const string SUPPLIER_NAME_MISSING = 'supplier_name_missing';

    public const string SUPPLIER_ADDRESS_MISSING = 'supplier_address_missing';

    public const string SUPPLIER_ICO_MISSING = 'supplier_ico_missing';

    public const string SUPPLIER_VAT_ID_MISSING = 'supplier_vat_id_missing';

    public const string BUYER_NAME_MISSING = 'buyer_name_missing';

    public const string BUYER_VAT_ID_MISSING = 'buyer_vat_id_missing';

    /** Důvod pro každý chybějící údaj; karta vystavení je ukáže všechny najednou (#1160). */
    public const array REASONS = [
        self::SUPPLIER_NAME_MISSING => 'Doklad nejde vystavit: v údajích firmy chybí jméno.',
        self::SUPPLIER_ADDRESS_MISSING => 'Doklad nejde vystavit: v údajích firmy chybí úplné sídlo (číslo domu, obec, PSČ a stát).',
        self::SUPPLIER_ICO_MISSING => 'Doklad nejde vystavit: v údajích firmy chybí IČO.',
        self::SUPPLIER_VAT_ID_MISSING => 'Doklad nejde vystavit: plátce DPH potřebuje na dokladu DIČ a v údajích firmy chybí.',
        self::BUYER_NAME_MISSING => 'Doklad nejde vystavit: zákazník zakázky nemá jméno.',
        self::BUYER_VAT_ID_MISSING => 'Doklad nejde vystavit: při přenesení daňové povinnosti musí být na dokladu DIČ zákazníka a to chybí.',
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
            self::SUPPLIER_NAME_MISSING => self::blank($supplier['name']),
            self::SUPPLIER_ADDRESS_MISSING => self::blank($address['building_number'] ?? null) || self::blank($address['city'] ?? null)
                || self::blank($address['postal_code'] ?? null) || self::blank($address['country'] ?? null),
            self::SUPPLIER_ICO_MISSING => self::blank($supplier['ico']),
            self::SUPPLIER_VAT_ID_MISSING => $supplier['vat_payer'] && self::blank($supplier['dic']),
            self::BUYER_NAME_MISSING => self::blank($buyer['name']),
            self::BUYER_VAT_ID_MISSING => $customerOwesVat && self::blank($buyer['dic']),
        ]));
        if ($missing !== []) {
            throw new Rejection($missing[0], self::REASONS[$missing[0]], ['missing' => $missing]);
        }
    }

    private static function blank(?string $value): bool
    {
        return Blank::is($value);
    }
}
