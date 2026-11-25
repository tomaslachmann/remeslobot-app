<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetails;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zapsat údaje firmy?“ (#1474): údaje firmy pro doklady, které Bára zjistila v registru firem nebo jí je řekl
 * řemeslník, zapíše až jeho souhlas, stejně jako fakturační údaje zákazníka (`set_person_billing_details`). Návrh
 * zakládá nástroj `propose_company_details`; po „ano“ zapíše {@see ConfirmCompanyDetails} za řemeslníka jako ruční
 * údaje ({@see CompanyDetails::told()}).
 *
 * Vstup jsou údaje v jednom tvaru a verze firmy, kterou Bára viděla: údaje se nahrazují celé, takže novější zápis
 * (karta údajů v aplikaci, jiný telefon) zastaralý návrh nepřepíše, skončí konfliktem. Text karty říká všechno, co
 * se zapíše, co se smaže a jak se mění plátcovství DPH, ať řemeslník schvaluje přesně to, co bude na dokladech.
 *
 * Podpis zařízení příkaz nechce, stejně jako potvrzení údajů firmy v aplikaci a fakturační údaje zákazníka: akce je
 * „na potvrzení, dokud řemeslník oblast nepovolí“, podpis chce jen bankovní účet (CONTEXT: Bankovní účet firmy).
 */
final readonly class SetCompanyDetailsCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_company_details';

    /** Pole vstupu: verze firmy a údaje po částech (chybějící je `null`). */
    private const array FIELDS = ['expected_version', 'name', 'street', 'building_number', 'city', 'postal_code', 'country', 'ico', 'dic', 'vat_payer', 'registry_entry'];

    /** Jak se pole údajů jmenuje na kartě, když se smaže. */
    private const array LABELS = ['address' => 'sídlo', 'ico' => 'IČO', 'dic' => 'DIČ', 'registry_entry' => 'údaj o zápisu v rejstříku'];

    public function __construct(private Actions $actions) {}

    /**
     * Vstup příkazu z údajů řečených Báře; tvar IČO, DIČ, státu a délku údaje o zápisu ověří {@see self::details()}.
     *
     * @return array<string, mixed>
     *
     * @throws Rejection údaje nemají platný tvar
     */
    public static function input(int $version, string $name, ?BusinessAddress $address, ?string $ico, ?string $dic, bool $vatPayer, ?string $registryEntry): array
    {
        $input = [
            'expected_version' => $version, 'name' => $name, 'street' => $address?->street, 'building_number' => $address?->buildingNumber,
            'city' => $address?->city, 'postal_code' => $address?->postalCode, 'country' => $address?->country, 'ico' => $ico, 'dic' => $dic,
            'vat_payer' => $vatPayer, 'registry_entry' => $registryEntry,
        ];
        $details = self::details($input);

        return [...$input, 'name' => $details->name, 'street' => $details->address?->street, 'building_number' => $details->address?->buildingNumber,
            'city' => $details->address?->city, 'postal_code' => $details->address?->postalCode, 'country' => $details->address?->country,
            'ico' => $details->ico?->value, 'dic' => $details->dic, 'registry_entry' => $details->registryEntry];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'zápis údajů firmy';
    }

    /** „Zapsat údaje firmy? Údaje: Jan Hájek, Dlouhá 12, 11000 Praha, CZ, IČO 08812349, neplátce DPH, zápis v rejstříku: ….“ */
    public function text(array $input): ?string
    {
        try {
            $details = self::details($input);
        } catch (Rejection) {
            return null;
        }
        $current = self::fields(Company::current());
        $new = self::fieldsOf($details);
        $address = $details->address;
        $parts = array_filter([
            $details->name,
            $address === null ? null : self::joined([$address->street, $address->buildingNumber], ' '),
            $address === null ? null : self::joined([$address->postalCode, $address->city], ' '),
            $address?->country,
            $details->ico === null ? null : "IČO {$details->ico->value}",
            $details->dic === null ? null : "DIČ {$details->dic}",
            $details->vatPayer ? 'plátce DPH' : 'neplátce DPH',
            $details->registryEntry === null ? null : "zápis v rejstříku: {$details->registryEntry}",
        ], fn (?string $part) => $part !== null && $part !== '');
        $cleared = array_keys(array_filter(self::LABELS, fn (string $label, string $field) => $current[$field] !== null && $new[$field] === null, ARRAY_FILTER_USE_BOTH));
        $text = sprintf('Zapsat údaje firmy? Údaje: %s.', implode(', ', $parts));
        if ($current['vat_payer'] !== $details->vatPayer) {
            $text .= $details->vatPayer ? ' Firma bude nově plátcem DPH.' : ' Firma už nebude plátcem DPH.';
        }

        return $cleared === [] ? $text : $text.' Smaže se: '.implode(', ', array_map(fn (string $field) => self::LABELS[$field], $cleared)).'.';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $details = self::details($input);
        $details->requireVatId();
        // Karta bez účinku by řemeslníka jen zdržela.
        if (self::fieldsOf($details) === self::fields(Company::current())) {
            throw new Rejection('unchanged', 'Údaje firmy už jsou zapsané přesně takhle, není co měnit.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $action = new ConfirmCompanyDetails(self::details($command->input), PayloadFields::count($command->input, 'expected_version', 'invalid_payload'));
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, $action, $command->idempotencyKey);
    }

    /**
     * Ověřené údaje ze vstupu. Jméno, sídlo, IČO a DIČ mají tentýž tvar a tatáž pravidla jako fakturační údaje
     * ({@see BillingDetails::told()}); údaj o zápisu jen délku ({@see CompanyDetails::REGISTRY_ENTRY_MAX}).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    private static function details(array $input): CompanyDetails
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        PayloadFields::count($input, 'expected_version', 'invalid_payload');
        $part = fn (string $field): ?string => is_string($input[$field]) || $input[$field] === null
            ? $input[$field]
            : throw new Rejection('invalid_payload', "Pole {$field} musí být text, nebo null.");
        $vatPayer = is_bool($input['vat_payer']) ? $input['vat_payer'] : throw new Rejection('invalid_payload', 'Pole vat_payer musí být true, nebo false.');
        $told = BillingDetails::told($part('name'), new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country')), $part('ico'), $part('dic'));
        $registryEntry = $part('registry_entry');
        if ($registryEntry !== null && mb_strlen($registryEntry) > CompanyDetails::REGISTRY_ENTRY_MAX) {
            throw new Rejection('registry_entry_too_long', sprintf('Údaj o zápisu v rejstříku má nejvýš %d znaků.', CompanyDetails::REGISTRY_ENTRY_MAX));
        }

        return CompanyDetails::told(
            $told->name ?? throw new Rejection('company_name_required', 'Údaje firmy potřebují jméno firmy.'),
            $told->ico === null ? null : Ico::parse($told->ico),
            $told->dic,
            $vatPayer,
            $told->address,
            $registryEntry,
        );
    }

    /**
     * Údaje firmy v okamžiku čtení, ve stejném tvaru jako {@see fieldsOf()}, k přesnému porovnání.
     *
     * @return array{name: string, address: array<string, string|null>|null, ico: string|null, dic: string|null, vat_payer: bool, registry_entry: string|null}
     */
    private static function fields(Company $company): array
    {
        return [
            'name' => $company->name,
            'address' => self::parts(new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country)),
            'ico' => $company->ico, 'dic' => $company->dic, 'vat_payer' => $company->vat_payer, 'registry_entry' => $company->registry_entry,
        ];
    }

    /** @return array{name: string, address: array<string, string|null>|null, ico: string|null, dic: string|null, vat_payer: bool, registry_entry: string|null} */
    private static function fieldsOf(CompanyDetails $details): array
    {
        return [
            'name' => $details->name, 'address' => self::parts($details->address), 'ico' => $details->ico?->value, 'dic' => $details->dic,
            'vat_payer' => $details->vatPayer, 'registry_entry' => $details->registryEntry,
        ];
    }

    /**
     * Sídlo po částech; bez jediné části `null`.
     *
     * @return array<string, string|null>|null
     */
    private static function parts(?BusinessAddress $address): ?array
    {
        $parts = $address === null ? [] : (array) $address;

        return array_filter($parts, fn (?string $part) => $part !== null) === [] ? null : $parts;
    }

    /** @param  list<string|null>  $parts */
    private static function joined(array $parts, string $glue): string
    {
        return implode($glue, array_filter($parts, fn (?string $part) => $part !== null));
    }
}
