<?php

namespace App\Domain\Proposals\Commands\SetCompanyDetailsFromRegister;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\BusinessRegister\Ico;
use App\Domain\BusinessRegister\LegalForm;
use App\Domain\BusinessRegister\RegisteredBusiness;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DetailsCard\CompanyDetailsCard;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Převzít údaje firmy z registru?“ (#1497): firmu, kterou Bára našla v registru (`search_business_register`) podle
 * IČO nebo jména, které řemeslník řekl, převezme celou se zdrojem `register` ({@see CompanyDetails::fromRegister()}):
 * název, sídlo, IČO, DIČ, plátcovství, údaj o zápisu (i prázdný), právní formu a činnosti. Nic se nemíchá se starými
 * údaji. Údaje načte nástroj `propose_company_details` z registru sám podle IČO, z modelu je nepřebírá, a vstup karty je
 * nese celé: po souhlasu se registr znovu neptá (zápis běží v transakci exekutoru) a podpis váže přesně to, co karta ukázala.
 *
 * Karta, podpis a zápis jsou tytéž jako u ručně řečených údajů ({@see CompanyDetailsCard}): změna IČO (i nic → IČO)
 * nebo plátcovství DPH chce podpis (#1498, zakladatel 25. 11. 2026: „Podpis jen DPH a IČO (Doporučeno)“).
 */
final readonly class SetCompanyDetailsFromRegisterCommand implements ComposesText, LabelsKind, SignsByContent
{
    public const string NAME = 'set_company_from_register';

    private const string CODE = 'invalid_payload';

    /** Pole vstupu: verze firmy a subjekt, jak ho vede registr (chybějící je `null`). */
    private const array FIELDS = ['expected_version', 'ico', 'name', 'dic', 'vat_payer', 'street', 'building_number', 'city', 'postal_code', 'country',
        'legal_form', 'legal_form_name', 'economic_activities', 'file_number', 'in_trade_register_only'];

    public function __construct(private CompanyDetailsCard $card) {}

    /**
     * Vstup příkazu ze subjektu, který vrátil registr.
     *
     * @return array<string, mixed>
     */
    public static function input(int $version, RegisteredBusiness $business): array
    {
        $address = $business->address;

        return [
            'expected_version' => $version, 'ico' => $business->ico->value, 'name' => $business->name, 'dic' => $business->dic, 'vat_payer' => $business->vatPayer,
            'street' => $address?->street, 'building_number' => $address?->buildingNumber, 'city' => $address?->city, 'postal_code' => $address?->postalCode,
            'country' => $address?->country, 'legal_form' => $business->legalForm?->value, 'legal_form_name' => $business->legalFormName,
            'economic_activities' => $business->economicActivities === null ? null : array_map(fn (EconomicActivity $activity) => $activity->toArray(), $business->economicActivities),
            'file_number' => $business->fileNumber, 'in_trade_register_only' => $business->inTradeRegisterOnly,
        ];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'převzetí údajů firmy z registru';
    }

    /** „Převzít údaje firmy z registru? Mění se IČO: nic → 08812349; …“ */
    public function text(array $input): ?string
    {
        try {
            return CompanyDetailsCard::text('Převzít údaje firmy z registru?', self::details($input));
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

    public function requiresSignatureFor(array $input): bool
    {
        try {
            return CompanyDetailsCard::requiresSignature(self::details($input));
        } catch (Rejection) {
            return false;
        }
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $details = self::details($command->input);
            $version = PayloadFields::count($command->input, 'expected_version', self::CODE);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->card->execute($actor, $command, $details, $version);
    }

    /**
     * Údaje subjektu ze vstupu, složené stejně jako při převzetí z registru v aplikaci ({@see CompanyDetails::fromRegister()}).
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    private static function details(array $input): CompanyDetails
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        PayloadFields::count($input, 'expected_version', self::CODE);
        $part = fn (string $field): ?string => PayloadFields::nullableText($input, $field, self::CODE);
        $legalForm = $part('legal_form');
        $address = new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country'));
        // Subjekt bez sídla v registru má sídlo `null`, ne prázdné ({@see self::input()}).
        $located = array_filter([$address->street, $address->buildingNumber, $address->city, $address->postalCode, $address->country], fn (?string $part) => $part !== null) !== [];

        return CompanyDetails::fromRegister(new RegisteredBusiness(
            Ico::parse(PayloadFields::text($input, 'ico', self::CODE)), PayloadFields::text($input, 'name', self::CODE), $part('dic'),
            PayloadFields::flag($input, 'vat_payer', self::CODE), $located ? $address : null,
            $legalForm === null ? null : LegalForm::parse($legalForm), null, null, $part('legal_form_name'), self::activities($input),
            $part('file_number'), PayloadFields::flag($input, 'in_trade_register_only', self::CODE),
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<EconomicActivity>|null
     *
     * @throws Rejection
     */
    private static function activities(array $input): ?array
    {
        $activities = $input['economic_activities'] ?? null;
        if ($activities === null) {
            return null;
        }
        if (! is_array($activities) || ! array_is_list($activities)) {
            throw new Rejection(self::CODE, 'Pole economic_activities musí být seznam, nebo null.');
        }

        return array_map(function (mixed $activity): EconomicActivity {
            /** @var array<string, mixed> $fields */
            $fields = is_array($activity) ? $activity : [];
            PayloadFields::only($fields, ['code', 'name'], [], self::CODE);

            return new EconomicActivity(PayloadFields::text($fields, 'code', self::CODE), PayloadFields::nullableText($fields, 'name', self::CODE));
        }, $activities);
    }
}
