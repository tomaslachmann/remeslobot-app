<?php

namespace App\Domain\Proposals\Commands\ProposeAppointmentTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\Appointment\PreviousTime;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;

/**
 * Řemeslník potvrdil jiný čas, který mu Bára navrhla k podržení (#1073, zakladatel 14. 11. 2026: „Bára navrhne
 * čas sama (Recommended)“): podržení dostane nový čas za řemeslníka a čeká na zákazníka ({@see ProposeAppointmentTime}).
 * Původní čas podržení se tím uvolní, nový termín nevzniká. Vstup je `appointment_id`, verze termínu, na kterou
 * se karta ptala (starou odpověď po novém čase akce odmítne konfliktem), a části nového času (`parts`, ISO 8601).
 * Běží za řemeslníka, který odpověděl, bez podpisu; čas, který mezitím přestal jít nebo ho
 * drží jiný čekající termín (`clearOfPending`), akce odmítne a karta skončí `failed`. Nepovinné `chosen_by` je aktér
 * termínu ({@see Parties}), který čas vybral (Bára v řešení srážky od Hlídače i v kartě „Jiný čas“, #1709): akce čas
 * ověří za něj, Bářin čas tedy znovu z kalendáře, i když krok provádí řemeslník.
 *
 * Nepovinné `previous_parts` nese původní čas přesouvaného termínu jen pro kartu ({@see PreviousTime}, #1978); akce ho nečte.
 *
 * Smí být krokem příkazu v řetězu (řešení srážky, #352; přesun z věty řemeslníka před zprávou, #1601). Kartu smí schválit
 * dohoda o termínech, která přesun pro zákazníka termínu povolí ({@see GrantedByAgreement}, #1613 část C); dohodou ji
 * vyřizuje jen nástroj z jeho pokynu (`reschedule_appointment`, zápis nepřítomnosti a obsazeného času, #1611).
 */
final readonly class ProposeAppointmentTimeCommand implements ChainableCommand, GrantedByAgreement, InformsCustomer
{
    public const string NAME = 'propose_appointment_time';

    public function __construct(private Actions $actions, private Parties $parties) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['appointment_id', 'version', 'parts'], ['chosen_by', PreviousTime::FIELD], 'invalid_payload');
        PreviousTime::validate($input);
        PayloadFields::id($input, 'appointment_id', 'invalid_payload');
        PayloadFields::count($input, 'version', 'invalid_payload');
        if (array_key_exists('chosen_by', $input)) {
            PayloadFields::oneOf($input, 'chosen_by', $this->parties->names(), 'invalid_payload');
        }

        if (IsoTimeRange::listFromFields($input['parts']) === null) {
            throw new Rejection('invalid_payload', 'Části nového času potřebují začátek a konec v ISO 8601 s posunem.');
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

    public function grantedActions(array $input): array
    {
        return [self::propose($input)];
    }

    /** Zprávu s novým časem posílá krok po přesunu. */
    public function messageWindows(array $input): array
    {
        return [];
    }

    /**
     * Dokud přesouvaný termín nezačal (pak by zákazník čekal v původním čase) a dokud neskončí lhůta na potvrzení nového
     * času, jakou přesun dostane.
     *
     * @throws Rejection
     */
    public function mustKnowBy(array $input): array
    {
        /** @var array{appointment_id: string} $input ověřený vstup */
        $appointment = AggregateLookup::find(Appointment::class, $input['appointment_id']);
        $times = AppointmentTimes::of(self::propose($input)->during, Company::current()->timezone);
        // Domluvený termín má strop svým začátkem; čas, který kdysi nahradil, už nic neznamená.
        $original = $appointment->state === AppointmentState::Agreed ? null : $appointment->originalStartsAt();

        return [$appointment->startsAt(), app(HoldDeadline::class)->expiresAt($times, CarbonImmutable::now(), $original)];
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, self::propose($command->input), $command->idempotencyKey);
    }

    /**
     * Přesun, který příkaz z ověřeného vstupu provede.
     *
     * @param  array<string, mixed>  $input
     */
    private static function propose(array $input): ProposeAppointmentTime
    {
        /** @var array{appointment_id: string, version: int, parts: list<array<string, string>>, chosen_by?: string} $input ověřený vstup */
        $parts = IsoTimeRange::listFromFields($input['parts']) ?? [];

        return new ProposeAppointmentTime($input['appointment_id'], $parts, $input['version'], clearOfPending: true, chosenBy: $input['chosen_by'] ?? null);
    }
}
