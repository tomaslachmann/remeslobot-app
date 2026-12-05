<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetails;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\Ico;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DetailsCard\CompanyDetailsCard;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Změnit údaje firmy?“ (#1474): údaje firmy pro doklady, které Báře řekl řemeslník, zapíše až jeho souhlas,
 * stejně jako fakturační údaje zákazníka (`set_person_billing_details`). Návrh zakládá nástroj
 * `propose_company_details`; po „ano“ zapíše {@see ConfirmCompanyDetails} za řemeslníka jako ruční
 * údaje ({@see CompanyDetails::told()}). Firmu z registru navrhuje `set_company_from_register` (#1497).
 *
 * Vstup jsou údaje v jednom tvaru a verze firmy, kterou Bára viděla: údaje se nahrazují celé, takže novější zápis
 * (karta údajů v aplikaci, jiný telefon) zastaralý návrh nepřepíše, skončí konfliktem. Karta u každého měněného
 * údaje ukáže staré → nové (i smazání), co se nemění, na ní není (review #1496 S1).
 *
 * Podpis zařízení podle obsahu (#1498, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“): karta, která
 * mění IČO (i nic → IČO) nebo plátcovství DPH, chce podpis a po souhlasu zapíše `ConfirmSignedCompanyDetails` ({@see CompanyDetailsCard});
 * jméno, sídlo, DIČ (i u plátce DPH) a údaj o zápisu stačí potvrdit. Verze ve vstupu váže rozhodnutí na stav firmy,
 * ze kterého vzniklo: pozdější změna firmy skončí konfliktem.
 */
final readonly class SetCompanyDetailsCommand implements ComposesText, LabelsKind, SignsByContent
{
    public const string NAME = 'set_company_details';

    /** Pole vstupu: verze firmy a údaje po částech (chybějící je `null`). */
    private const array FIELDS = ['expected_version', 'name', 'street', 'building_number', 'city', 'postal_code', 'country', 'ico', 'dic', 'vat_payer', 'registry_entry'];

    public function __construct(private CompanyDetailsCard $card) {}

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
            return CompanyDetailsCard::text('Změnit údaje firmy?', self::details($input));
        } catch (Rejection) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        CompanyDetailsCard::validate(self::details($input));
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

        return CompanyDetailsCard::requiresSignature($details);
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
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->card->execute($actor, $command, $details, $version);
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
}
