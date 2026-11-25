<?php

namespace App\Http\Resources\BusinessRegister;

use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Details\CompanyDetails;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Subjekt z registru, jak ho řemeslník uvidí na kartě. `legal_form` je kód právní formy
 * z číselníku ARES (101 = fyzická osoba podnikající podle živnostenského zákona). `registry_entry` je věta
 * o zápisu v rejstříku, kterou potvrzení z registru uloží k firmě (#1473), složená stejně jako při potvrzení.
 *
 * @property RegisteredBusiness $resource
 */
final class RegisteredBusinessResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{ico: string, name: string, dic: string|null, vat_payer: bool, address: BusinessAddressResource|null, legal_form: string|null, legal_form_name: string|null, economic_activities: AnonymousResourceCollection<int, EconomicActivityResource>|null, established_on: string|null, ceased_on: string|null, registry_entry: string|null} */
    public function toArray(Request $request): array
    {
        $business = $this->resource;

        return [
            'ico' => $business->ico->value,
            'name' => $business->name,
            'dic' => $business->dic,
            'vat_payer' => $business->vatPayer,
            'address' => $business->address === null ? null : new BusinessAddressResource($business->address),
            'legal_form' => $business->legalForm?->value,
            'legal_form_name' => $business->legalFormName,
            'economic_activities' => $business->economicActivities === null ? null : EconomicActivityResource::collection($business->economicActivities),
            'established_on' => $business->establishedOn,
            'ceased_on' => $business->ceasedOn,
            'registry_entry' => CompanyDetails::fromRegister($business)->registryEntry,
        ];
    }
}
