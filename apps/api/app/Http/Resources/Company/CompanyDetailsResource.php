<?php

namespace App\Http\Resources\Company;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Http\Resources\BusinessRegister\BusinessAddressResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Údaje firmy a jejich verze pro další změnu. `source` a `confirmed_at` jsou null, dokud je
 * řemeslník nepotvrdil; `address` je null, když sídlo chybí celé.
 *
 * @property Company $resource
 */
final class CompanyDetailsResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{name: string, ico: string|null, dic: string|null, vat_payer: bool, legal_form_name: string|null, economic_activities: list<array{code: string, name: string|null}>|null, address: BusinessAddressResource|null, source: 'register'|'manual'|null, confirmed_at: string|null, version: int} */
    public function toArray(Request $request): array
    {
        $company = $this->resource;
        $address = new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country);

        return [
            'name' => $company->name,
            'ico' => $company->ico,
            'dic' => $company->dic,
            'vat_payer' => $company->vat_payer,
            'legal_form_name' => $company->legal_form_name,
            'economic_activities' => $company->economic_activities,
            'address' => array_filter((array) $address, fn ($part) => $part !== null) === [] ? null : new BusinessAddressResource($address),
            'source' => $company->details_source?->value,
            'confirmed_at' => $company->details_confirmed_at?->toIso8601String(),
            'version' => $company->version,
        ];
    }
}
