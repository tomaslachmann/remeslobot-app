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
use App\Domain\Company\Actions\ConfirmSignedCompanyDetails;
use App\Domain\Company\Company;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DetailsCard\DetailsCard;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zapsat údaje firmy?“ (#1474): údaje firmy pro doklady, které Bára zjistila v registru firem nebo jí je řekl
 * řemeslník, zapíše až jeho souhlas, stejně jako fakturační údaje zákazníka (`set_person_billing_details`). Návrh
 * zakládá nástroj `propose_company_details`; po „ano“ zapíše {@see ConfirmCompanyDetails} za řemeslníka jako ruční
 * údaje ({@see CompanyDetails::told()}).
 *
 * Vstup jsou údaje v jednom tvaru a verze firmy, kterou Bára viděla: údaje se nahrazují celé, takže novější zápis
 * (karta údajů v aplikaci, jiný telefon) zastaralý návrh nepřepíše, skončí konfliktem. Karta u každého měněného
 * údaje ukáže staré → nové (i smazání), co se nemění, na ní není (review #1496 S1).
 *
 * Podpis zařízení podle obsahu (#1498, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“): karta, která
 * mění IČO (i nic → IČO) nebo plátcovství DPH, chce podpis a po souhlasu zapíše {@see ConfirmSignedCompanyDetails};
 * jméno, sídlo, DIČ (i u plátce DPH) a údaj o zápisu stačí potvrdit. Verze ve vstupu váže rozhodnutí na stav firmy,
 * ze kterého vzniklo: pozdější změna firmy skončí konfliktem.
 */
final readonly class SetCompanyDetailsCommand implements ComposesText, LabelsKind, SignsByContent
{
    public const string NAME = 'set_company_details';

    /** Pole vstupu: verze firmy a údaje po částech (chybějící je `null`). */
    private const array FIELDS = ['expected_version', 'name', 'street', 'building_number', 'city', 'postal_code', 'country', 'ico', 'dic', 'vat_payer', 'registry_entry'];

    /** Jak se údaj jmenuje na kartě. */
    private const array LABELS = ['name' => 'jméno', 'address' => 'sídlo', 'ico' => 'IČO', 'dic' => 'DIČ'];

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

    /** „Změnit údaje firmy? Mění se zápis v rejstříku: nic → Fyzická osoba zapsaná v živnostenském rejstříku.“ Co se nemění, na kartě není. */
    public function text(array $input): ?string
    {
        try {
            $changes = self::changes(Company::current(), self::details($input));
        } catch (Rejection) {
            return null;
        }

        // Věta z registru končí tečkou, karta by měla dvě.
        return sprintf('Změnit údaje firmy? Mění se %s.', rtrim(implode('; ', $changes), '.'));
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        $details = self::details($input);
        $details->requireVatId();
        $company = Company::current();
        // Karta bez účinku by řemeslníka jen zdržela.
        if (self::changes($company, $details) === []) {
            throw new Rejection('unchanged', 'Údaje firmy už jsou zapsané přesně takhle, není co měnit.');
        }
    }

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    /** Mění karta IČO nebo plátcovství DPH proti firmě, jak je teď? Neplatný vstup odmítne až `validate()`. */
    public function requiresSignatureFor(array $input): bool
    {
        try {
            $details = self::details($input);
        } catch (Rejection) {
            return false;
        }

        return $details->changesIdentityOf(Company::current());
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $details = self::details($command->input);
            $version = PayloadFields::count($command->input, 'expected_version', 'invalid_payload');
            // Podepsaný souhlas jde jen z karty, která podpis chtěla; jinak stráž akce změnu IČO a DPH odmítne.
            $action = $command->signature === null
                ? new ConfirmCompanyDetails($details, $version)
                : ConfirmSignedCompanyDetails::fromApproved($command, $details, $version);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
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
        $part = fn (string $field): ?string => PayloadFields::nullableText($input, $field, 'invalid_payload');
        $vatPayer = PayloadFields::flag($input, 'vat_payer', 'invalid_payload');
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
     * Změny proti údajům firmy, každá jako „staré → nové“ ({@see DetailsCard::changes()}), pak plátcovství DPH
     * a údaj o zápisu.
     *
     * @return list<string>
     *
     * @throws Rejection uložené údaje nemají platný tvar
     */
    private static function changes(Company $company, CompanyDetails $details): array
    {
        $before = BillingDetails::told($company->name, new BusinessAddress($company->address_street, $company->address_building_number, $company->address_city, $company->address_postal_code, $company->address_country), $company->ico, $company->dic);
        $after = BillingDetails::told($details->name, $details->address, $details->ico?->value, $details->dic);
        $vatPayer = fn (bool $payer) => $payer ? 'plátce' : 'neplátce';

        return [
            ...DetailsCard::changes($before, $after, self::LABELS),
            ...($company->vat_payer === $details->vatPayer ? [] : [DetailsCard::change('plátcovství DPH', $vatPayer($company->vat_payer), $vatPayer($details->vatPayer))]),
            ...($company->registry_entry === $details->registryEntry ? [] : [DetailsCard::change('zápis v rejstříku', $company->registry_entry, $details->registryEntry)]),
        ];
    }
}
