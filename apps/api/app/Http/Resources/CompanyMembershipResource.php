<?php

namespace App\Http\Resources;

use App\Domain\Users\CompanyMembership;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Firma přihlášeného uživatele s jeho rolí a parťákem firmy (#457): jméno, rod, tvary jména pro texty aplikace a ukázka hlasu.
 * `timezone` je IANA název pásma firmy (#686): aplikace v něm ukazuje okamžiky, které chodí v UTC (čas zprávy, „dnes“).
 *
 * @property CompanyMembership $resource
 */
final class CompanyMembershipResource extends JsonResource
{
    /** Bez obalu `data`, stejně jako ostatní odpovědi API. */
    public static $wrap = null;

    /** @return array{id: string, name: string, role: string, timezone: string, assistant: array{name: string, gender: 'female'|'male', forms: array{genitive: string, dative: string, accusative: string, instrumental: string, possessive_plural: string}, sample_url: string|null}} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->companyId,
            'name' => $this->resource->name,
            'role' => $this->resource->role->value,
            'timezone' => $this->resource->timezone->name,
            'assistant' => [
                'name' => $this->resource->assistant->name,
                'gender' => $this->resource->assistant->gender->value,
                'forms' => $this->resource->assistant->forms,
                'sample_url' => $this->resource->assistant->sampleUrl,
            ],
        ];
    }
}
