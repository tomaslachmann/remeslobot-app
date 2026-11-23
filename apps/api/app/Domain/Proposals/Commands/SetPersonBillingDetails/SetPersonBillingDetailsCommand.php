<?php

namespace App\Domain\Proposals\Commands\SetPersonBillingDetails;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Karta „Zapsat fakturační údaje?“ (#48 krok 4b): Bára údaje zákazníka (z registru firem nebo řečené řemeslníkem)
 * nezapíše sama, dokud jí řemeslník oblast nepovolí ({@see SetPersonBillingDetails} je `ConfirmUntilGranted`).
 * Návrh zakládá nástroj `propose_billing_details`; po „ano“ zapíše stejná akce za řemeslníka.
 *
 * Vstup jsou údaje už v jednom tvaru ({@see BillingDetails::told()}) a verze člověka, kterou Bára viděla: údaje
 * se nahrazují celé, takže novější zápis zastaralý návrh nepřepíše, skončí konfliktem. Text karty říká všechno,
 * co se zapíše, i co se smaže, ať řemeslník schvaluje přesně to, co na dokladu bude.
 *
 * TODO(#296): text karty (obsah návrhu) je kopie osobních údajů; výmaz člověka ho musí smazat.
 */
final readonly class SetPersonBillingDetailsCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_person_billing_details';

    /** Pole vstupu: člověk, verze a údaje po částech (chybějící je `null`). */
    private const array FIELDS = ['person_id', 'expected_version', 'name', 'street', 'building_number', 'city', 'postal_code', 'country', 'ico', 'dic'];

    /** Jak se pole údajů jmenuje na kartě, když se smaže. */
    private const array LABELS = ['name' => 'fakturační název', 'address' => 'adresa', 'ico' => 'IČO', 'dic' => 'DIČ'];

    public function __construct(private Actions $actions) {}

    /**
     * Vstup příkazu z ověřených údajů.
     *
     * @return array<string, mixed>
     */
    public static function input(string $personId, int $version, BillingDetails $details): array
    {
        return [
            'person_id' => $personId, 'expected_version' => $version, 'name' => $details->name,
            'street' => $details->address?->street, 'building_number' => $details->address?->buildingNumber, 'city' => $details->address?->city,
            'postal_code' => $details->address?->postalCode, 'country' => $details->address?->country, 'ico' => $details->ico, 'dic' => $details->dic,
        ];
    }

    /**
     * Akce zápisu ze vstupu.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`
     */
    private static function action(array $input): SetPersonBillingDetails
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        $part = fn (string $field): ?string => is_string($input[$field]) || $input[$field] === null
            ? $input[$field]
            : throw new Rejection('invalid_payload', "Pole {$field} musí být text, nebo null.");

        return new SetPersonBillingDetails(
            (string) PayloadFields::id($input, 'person_id', 'invalid_payload'),
            $part('name'),
            new BusinessAddress($part('street'), $part('building_number'), $part('city'), $part('postal_code'), $part('country')),
            $part('ico'),
            $part('dic'),
            PayloadFields::count($input, 'expected_version', 'invalid_payload'),
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'zápis fakturačních údajů';
    }

    /** „Zapsat fakturační údaje? Komu: Jan Novák, +420 …. Údaje: Stavby Lipová s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 08812349.“ */
    public function text(array $input): ?string
    {
        try {
            [$person, $details] = self::read($input);
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $address = $details->address;
        $parts = array_filter([
            $details->name,
            $address === null ? null : self::joined([$address->street, $address->buildingNumber], ' '),
            $address === null ? null : self::joined([$address->postalCode, $address->city], ' '),
            $address?->country,
            $details->ico === null ? null : "IČO {$details->ico}",
            $details->dic === null ? null : "DIČ {$details->dic}",
        ], fn (?string $part) => $part !== null && $part !== '');
        $cleared = array_keys(array_filter(self::fields(BillingDetails::of($person)), fn (mixed $value, string $field) => $value !== null && self::fields($details)[$field] === null, ARRAY_FILTER_USE_BOTH));

        $text = $parts === []
            ? sprintf('Smazat fakturační údaje? Komu: %s.', $person->cardLabel())
            : sprintf('Zapsat fakturační údaje? Komu: %s. Údaje: %s.', $person->cardLabel(), implode(', ', $parts));

        return $parts === [] || $cleared === [] ? $text : $text.' Smaže se: '.implode(', ', array_map(fn (string $field) => self::LABELS[$field], $cleared)).'.';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        try {
            [$person, $details] = self::read($input);
        } catch (ModelNotFoundException) {
            // Člověk jiné firmy pod RLS neexistuje.
            throw new Rejection('invalid_payload', 'Člověk ve firmě není.');
        }
        // Karta bez účinku (stejné údaje, nebo smazání u člověka bez údajů) by řemeslníka jen zdržela.
        if ($details->changedFields(BillingDetails::of($person)) === []) {
            throw new Rejection('unchanged', 'Fakturační údaje už jsou zapsané přesně takhle, není co měnit.');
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
            $action = self::action($command->input);
        } catch (Rejection $rejection) {
            return new Result(Outcome::Rejected, null, ['code' => $rejection->reasonCode], $rejection->getMessage());
        }

        return $this->actions->run($actor, $action, $command->idempotencyKey);
    }

    /**
     * Nesloučený člověk a ověřené údaje ze vstupu, ve firmě z kontextu.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: Person, 1: BillingDetails}
     *
     * @throws Rejection|ModelNotFoundException
     */
    private static function read(array $input): array
    {
        $action = self::action($input);
        $details = BillingDetails::told($action->name, $action->address, $action->ico, $action->dic);

        return [UnmergedPerson::find($action->personId)->loadMissing('identifiers'), $details];
    }

    /** @return array{name: string|null, address: BusinessAddress|null, ico: string|null, dic: string|null} */
    private static function fields(BillingDetails $details): array
    {
        return ['name' => $details->name, 'address' => $details->address, 'ico' => $details->ico, 'dic' => $details->dic];
    }

    /** @param  list<string|null>  $parts */
    private static function joined(array $parts, string $glue): string
    {
        return implode($glue, array_filter($parts, fn (?string $part) => $part !== null));
    }
}
