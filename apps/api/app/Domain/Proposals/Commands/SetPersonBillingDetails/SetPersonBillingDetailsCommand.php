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
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DetailsCard\DetailsCard;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SignsByContent;
use App\Domain\Proposals\Subjects\SubjectRef;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Karta „Zapsat fakturační údaje?“ (#48 krok 4b): Bára údaje zákazníka (z registru firem nebo řečené řemeslníkem)
 * nezapíše sama, dokud jí řemeslník oblast nepovolí ({@see SetPersonBillingDetails} je `ConfirmUntilGranted`).
 * Návrh zakládá nástroj `propose_billing_details`; po „ano“ zapíše stejná akce za řemeslníka,
 * u karty se změnou IČO její podepsaná obdoba {@see SetSignedPersonBillingDetails}.
 *
 * Vstup jsou údaje už v jednom tvaru ({@see BillingDetails::told()}) a verze člověka, kterou Bára viděla: údaje
 * se nahrazují celé, takže novější zápis zastaralý návrh nepřepíše, skončí konfliktem. Text karty říká všechno,
 * co se zapíše, i co se smaže, a u nahrazovaného IČO „staré → nové“, ať řemeslník schvaluje přesně to, co na dokladu bude.
 *
 * Údaje od zákazníka (`relay_billing_details`, #1564) nesou ve vstupu `note`: větu, odkud údaje jsou, kterou karta
 * řekne na konci. Zápis ji nečte; řemeslník z ní pozná, že údaje neřekl on.
 *
 * Podpis podle obsahu (#1572, zakladatel 25. 11. 2026: „Face ID při změně IČO“): karta, která mění IČO člověka (i nic → IČO),
 * chce podpis zařízení; název, adresu a DIČ stačí potvrdit. Platí
 * bez ohledu na to, kdo údaj řekl. Verze ve vstupu váže rozhodnutí na údaje, ze kterých vzniklo.
 *
 * TODO(#296): text karty (obsah návrhu) je kopie osobních údajů; výmaz člověka ho musí smazat.
 */
final readonly class SetPersonBillingDetailsCommand implements ComposesText, LabelsKind, SignsByContent
{
    public const string NAME = 'set_person_billing_details';

    /** Pole vstupu: člověk, verze a údaje po částech (chybějící je `null`). */
    private const array FIELDS = ['person_id', 'expected_version', 'name', 'street', 'building_number', 'city', 'postal_code', 'country', 'ico', 'dic'];

    /** Nepovinná věta karty o původu údajů (#1564). */
    private const string NOTE = 'note';

    /** Jak se pole údajů jmenuje na kartě, když se smaže. */
    private const array LABELS = ['name' => 'fakturační název', 'address' => 'adresa', 'ico' => 'IČO', 'dic' => 'DIČ'];

    public function __construct(private Actions $actions) {}

    /**
     * Vstup příkazu z ověřených údajů; `$note` je věta karty o původu údajů.
     *
     * @return array<string, mixed>
     */
    public static function input(string $personId, int $version, BillingDetails $details, ?string $note = null): array
    {
        return [
            'person_id' => $personId, 'expected_version' => $version, 'name' => $details->name,
            'street' => $details->address?->street, 'building_number' => $details->address?->buildingNumber, 'city' => $details->address?->city,
            'postal_code' => $details->address?->postalCode, 'country' => $details->address?->country, 'ico' => $details->ico, 'dic' => $details->dic,
            ...($note === null ? [] : [self::NOTE => $note]),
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
        PayloadFields::only($input, self::FIELDS, [self::NOTE], 'invalid_payload');
        $part = fn (string $field): ?string => PayloadFields::nullableText($input, $field, 'invalid_payload');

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

    /**
     * „Zapsat fakturační údaje? Komu: Jan Novák, +420 …. Údaje: Stavby Lipová s.r.o., Lipová 1522/53a, 50002 Hradec Králové, CZ, IČO 08812349.“
     * Nahrazované IČO karta řekne i jako „Mění se IČO: 08812349 → 27074358.“; s `note` na konci věta o původu údajů.
     */
    public function text(array $input): ?string
    {
        try {
            [$person, $details] = self::read($input);
            $note = array_key_exists(self::NOTE, $input) ? PayloadFields::text($input, self::NOTE, 'invalid_payload') : null;
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
        $parts = DetailsCard::parts($details);
        $cleared = DetailsCard::cleared(BillingDetails::of($person), $details);

        $text = $parts === []
            ? sprintf('Smazat fakturační údaje? Komu: %s.', $person->cardLabel())
            : sprintf('Zapsat fakturační údaje? Komu: %s. Údaje: %s.', $person->cardLabel(), implode(', ', $parts));

        $text = $parts === [] || $cleared === [] ? $text : $text.' Smaže se: '.implode(', ', array_map(fn (string $field) => self::LABELS[$field], $cleared)).'.';

        // Seznam údajů ukáže jen nové IČO; že nahrazuje jiné, řekne až tahle věta (smazané jmenuje „Smaže se“).
        if ($person->ico !== null && $details->ico !== null && $details->changesIcoOf($person)) {
            $text .= ' Mění se '.DetailsCard::change(self::LABELS['ico'], $person->ico, $details->ico).'.';
        }

        return $note === null ? $text : "{$text} {$note}";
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

    /** Bez znalosti obsahu podpis nechce; podle obsahu rozhoduje {@see self::requiresSignatureFor()}. */
    public function requiresSignature(): bool
    {
        return false;
    }

    /** Mění karta IČO člověka, jak ho má teď? Neplatný vstup a neznámého člověka odmítne až `validate()`. */
    public function requiresSignatureFor(array $input): bool
    {
        try {
            [$person, $details] = self::read($input);
        } catch (Rejection|ModelNotFoundException) {
            return false;
        }

        return $details->changesIcoOf($person);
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

        // Podpis v souhlasu má jen karta, která ho chtěla; nepodepsanou změnu IČO odmítne stráž akce.
        return $this->actions->run(
            $actor,
            $command->signature === null ? $action : SetSignedPersonBillingDetails::fromApproved($command, $action),
            $command->idempotencyKey,
            $command->signature,
        );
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
}
