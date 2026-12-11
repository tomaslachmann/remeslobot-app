<?php

namespace App\Domain\Assistant\Tools\BillingDetails;

use App\Domain\Actions\Rejection;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Billing\BillingDetails;

/**
 * Fakturační údaje ve volání nástroje: fakturační název, adresa po částech, IČO a DIČ. Jeden tvar pro návrh
 * řemeslníka `propose_billing_details` i pro údaje od zákazníka `relay_billing_details` (#1564): schéma vlastností
 * i převod na {@see BillingDetails::told()}, který je jen ověří.
 *
 * Schéma není strict ani u jednoho z nástrojů: strict schémata režimu customer jsou na stropu velikosti gramatiky
 * (`SchemaBudget::MAX_SCHEMA_SIZE`) a zvýšit ho jde jen po živém volání (#104). Vstup ověří {@see told()}: co není
 * text, je `null`, a IČO, DIČ a stát kontroluje {@see BillingDetails::told()}.
 */
final class BillingDetailsInput
{
    /**
     * Vlastnosti schématu nástroje s údaji.
     *
     * @return array<string, mixed>
     */
    public static function properties(): array
    {
        $text = fn (int $max, string $description) => ['type' => 'string', 'maxLength' => $max, 'description' => $description];

        return [
            'billing_name' => $text(255, 'Fakturační název (obchodní firma), na který se fakturuje. U soukromé osoby vynech, doklad pak nese její jméno.'),
            'address' => ['type' => 'object', 'properties' => [
                'street' => $text(255, 'Ulice (u obce bez ulic část obce).'),
                'building_number' => $text(32, 'Číslo domu, třeba 1522/53a.'),
                'city' => $text(255, 'Obec.'),
                'postal_code' => $text(16, 'PSČ.'),
                'country' => $text(2, 'Stát jako dvoupísmenný kód, CZ.'),
            ], 'additionalProperties' => false],
            'ico' => $text(16, 'IČO.'),
            'dic' => $text(16, 'DIČ, jak ho má registr (CZ…).'),
        ];
    }

    /**
     * Údaje z argumentů volání, jak zazněly; co chybí nebo není text, je `null`.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection neplatné IČO, DIČ nebo stát
     */
    public static function told(array $input): BillingDetails
    {
        $address = $input['address'] ?? null;
        $part = fn (mixed $value): ?string => is_string($value) ? $value : null;

        return BillingDetails::told(
            $part($input['billing_name'] ?? null),
            is_array($address) ? new BusinessAddress(
                $part($address['street'] ?? null), $part($address['building_number'] ?? null), $part($address['city'] ?? null),
                $part($address['postal_code'] ?? null), $part($address['country'] ?? null),
            ) : null,
            $part($input['ico'] ?? null),
            $part($input['dic'] ?? null),
        );
    }
}
