<?php

namespace App\Http\Requests\Company;

use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\InvalidIco;
use App\Domain\BusinessRegister\VatId;
use App\Domain\Company\Details\CompanyDetails;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Údaje firmy řečené ručně: registr subjekt nenašel, je to nová živnost, nebo registr neodpovídá.
 * IČO a sídlo jsou nepovinné; DIČ a stát se jen kontrolují tvarem (strukturované identifikátory).
 * Údaj o zápisu v rejstříku (#1473) je text pro doklad, jak ho řemeslník napsal; nechybí-li, má přednost
 * před větou z registru. Údaje se nahrazují celé, takže chybějící údaj smaže i dřívější.
 */
final class CompanyDetailsRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // Stejný strop jako hledání jménem v ARES.
            'name' => ['required', 'string', 'max:2000'],
            'ico' => ['nullable', 'string', 'max:32'],
            // Plátce DPH má vždy DIČ.
            'dic' => ['nullable', 'required_if_accepted:vat_payer', 'string', 'regex:'.VatId::PATTERN],
            'vat_payer' => ['required', 'boolean'],
            'address' => ['nullable', 'array:street,building_number,city,postal_code,country'],
            'address.street' => ['nullable', 'string', 'max:255'],
            'address.building_number' => ['nullable', 'string', 'max:32'],
            'address.city' => ['nullable', 'string', 'max:255'],
            'address.postal_code' => ['nullable', 'string', 'max:16'],
            'address.country' => ['nullable', 'string', 'regex:'.BusinessAddress::COUNTRY_PATTERN],
            // Údaj o zápisu v rejstříku, jak se tiskne u dodavatele na dokladu; konce řádků se uloží jako mezery.
            // Delší by na dokladu zabral několik řádků a mohl by ho posunout na další stranu.
            // Posílá se vždy, bez údaje jako null: údaje se nahrazují celé a vynechané pole by údaj potichu smazalo.
            'registry_entry' => ['present', 'nullable', 'string', 'max:'.CompanyDetails::REGISTRY_ENTRY_MAX],
            'version' => ['required', 'integer', 'min:1'],
        ];
    }

    /**
     * @throws InvalidIco IČO nemá platný tvar
     */
    public function details(): CompanyDetails
    {
        $ico = $this->input('ico');
        $address = $this->input('address');

        return CompanyDetails::told(
            $this->string('name')->value(),
            is_string($ico) ? Ico::parse($ico) : null,
            $this->filled('dic') ? $this->string('dic')->value() : null,
            $this->boolean('vat_payer'),
            is_array($address) ? new BusinessAddress(
                self::part($address, 'street'), self::part($address, 'building_number'), self::part($address, 'city'),
                self::part($address, 'postal_code'), self::part($address, 'country'),
            ) : null,
            $this->filled('registry_entry') ? $this->string('registry_entry')->value() : null,
        );
    }

    /** @param  array<mixed>  $address */
    private static function part(array $address, string $key): ?string
    {
        $value = $address[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
