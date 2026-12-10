<?php

namespace App\Http\Resources\Company;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Http\Resources\BusinessRegister\BusinessAddressResource;
use App\Http\Resources\BusinessRegister\EconomicActivityResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Údaje firmy a jejich verze pro další změnu. `source` a `confirmed_at` jsou null, dokud je
 * řemeslník nepotvrdil; `address` je null, když sídlo chybí celé. `registry_entry` je údaj o zápisu v rejstříku
 * k tisku na doklad (#1473), `registry_entry_source` odkud je (`manual` registr nepřepíše). `bank_accounts` jsou živé
 * účty firmy, výchozí první (#1559); bez účtu prázdný seznam.
 *
 * @property Company $resource
 */
final class CompanyDetailsResource extends JsonResource
{
    public static $wrap = null;

    /** @param Collection<int, BankAccount> $accounts */
    private function __construct(Company $company, private readonly Collection $accounts)
    {
        parent::__construct($company);
    }

    /**
     * Údaje firmy z kontextu i s jejími účty. Účty se čtou hned, v kontextu firmy (RLS), ne až při serializaci
     * odpovědi, která už může běžet mimo něj.
     */
    public static function current(): self
    {
        return new self(Company::current(), BankAccount::listed());
    }

    /** @return array{name: string, ico: string|null, dic: string|null, vat_payer: bool, legal_form: string|null, legal_form_name: string|null, economic_activities: AnonymousResourceCollection<int, EconomicActivityResource>|null, address: BusinessAddressResource|null, registry_entry: string|null, registry_entry_source: 'register'|'manual'|null, source: 'register'|'manual'|null, confirmed_at: string|null, version: int, bank_accounts: AnonymousResourceCollection<int, BankAccountResource>} */
    public function toArray(Request $request): array
    {
        $company = $this->resource;
        $address = new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country);

        return [
            'name' => $company->name,
            'ico' => $company->ico,
            'dic' => $company->dic,
            'vat_payer' => $company->vat_payer,
            'legal_form' => $company->legal_form,
            'legal_form_name' => $company->legal_form_name,
            'economic_activities' => $company->economic_activities === null ? null : EconomicActivityResource::collection($company->economic_activities),
            'address' => array_filter((array) $address, fn ($part) => $part !== null) === [] ? null : new BusinessAddressResource($address),
            'registry_entry' => $company->registry_entry,
            'registry_entry_source' => $company->registry_entry_source?->value,
            'source' => $company->details_source?->value,
            'confirmed_at' => $company->details_confirmed_at?->toIso8601String(),
            'version' => $company->version,
            'bank_accounts' => BankAccountResource::collection($this->accounts),
        ];
    }
}
