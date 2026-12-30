<?php

namespace App\Domain\Proposals\Commands\HoldForCustomer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Booking\AppointmentTimes;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ChainableCommand;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\InformsCustomer;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Podržení času za řemeslníka, které čeká na zákazníka (#1599, cesta „zeptej se ho“): první krok řetězu karty
 * `offer_appointment`, po něm odejde zpráva zákazníkovi. Vstup je zakázka, pracovník, druh a části času (ISO 8601).
 * Běží za řemeslníka, který kartu schválil ({@see HoldAppointment}), takže termín čeká na zákazníka a zákazník na něj
 * kývne stejně jako na každou nabídku řemeslníka (`confirm_offered_time`).
 *
 * Čas musí být volný: domluvený termín (`time_taken`) ani čekající termín jiného zákazníka (`collides_with_hold`,
 * zakladatel 4. 12. 2026: „Odmítnout a zeptat (Doporučeno)“) ho držet nesmí. Hlídá to při vzniku karty
 * {@see self::ensureFree()} a při provedení akce pod zámkem pracovníka (`clearOfPending`), takže stav, který se mezi
 * kartou a schválením změnil, kartu ukončí pravdivým selháním a zpráva zákazníkovi neodejde (řetěz na prvním selhání
 * skončí). Zakázka musí patřit zákazníkovi místnosti karty, ať zpráva jde tomu, komu se čas drží. Kartu smí schválit
 * dohoda o termínech, která podržení pro zákazníka zakázky povolí ({@see GrantedByAgreement}, #1613 část C).
 */
final readonly class HoldForCustomerCommand implements ChainableCommand, GrantedByAgreement, InformsCustomer
{
    public const string NAME = 'hold_for_customer';

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Vstup kroku: jediné místo, kde se skládá.
     *
     * @param  list<array{starts_at: string, ends_at: string}>  $parts
     * @return array<string, mixed>
     */
    public static function input(string $jobId, string $workerUserId, AppointmentKind $kind, array $parts): array
    {
        return ['job_id' => $jobId, 'worker_user_id' => $workerUserId, 'kind' => $kind->value, 'parts' => $parts];
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['job_id', 'worker_user_id', 'kind', 'parts'], [], self::CODE);
        $jobId = (string) PayloadFields::id($input, 'job_id', self::CODE);
        $worker = (string) PayloadFields::id($input, 'worker_user_id', self::CODE);
        PayloadFields::oneOf($input, 'kind', array_column(AppointmentKind::cases(), 'value'), self::CODE);
        $parts = IsoTimeRange::listFromFields($input['parts'])
            ?? throw new Rejection(self::CODE, 'Části času potřebují začátek a konec v ISO 8601 s posunem.');
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Nabídka času patří do místnosti zákazníka.');
        }
        try {
            $sameCustomer = JobCustomer::of($jobId) === RoomCustomer::of($subject->id);
        } catch (ModelNotFoundException) {
            $sameCustomer = false;
        }
        if (! $sameCustomer) {
            throw new Rejection(self::CODE, 'Zakázka nepatří zákazníkovi místnosti.');
        }
        self::ensureFree($worker, $parts);
    }

    /**
     * Odmítne čas, který drží domluvený termín pracovníka, nebo jiný čekající termín (podržení i nabídka). Čte
     * v kontextu firmy volajícího; pod zámkem to při provedení hlídá akce. `$except` jsou termíny, jejichž čas se
     * nepočítá: přesouvaný termín a jeho původní (přesun z věty řemeslníka, #1601).
     *
     * @param  list<TimeRange>  $parts
     * @param  list<string>  $except
     *
     * @throws Rejection `time_taken`, nebo `collides_with_hold` s prvním termínem (`collides_with_appointment_id`)
     */
    public static function ensureFree(string $workerUserId, array $parts, array $except = []): void
    {
        // Z kontejneru až tady: příkaz drží registr celý běh workeru.
        $appointments = app(StoredAppointments::class);
        foreach ($parts as $part) {
            if ($appointments->agreedFor($workerUserId, $part, $except) !== []) {
                throw new Rejection('time_taken', 'V tom čase už je domluvený jiný termín.');
            }
        }
        $pending = $appointments->pendingIn($workerUserId, $parts, $except);
        if ($pending !== []) {
            throw new Rejection('collides_with_hold', 'Čas drží jiný čekající termín.', ['collides_with_appointment_id' => $pending[0]]);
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
        return [self::hold($input)];
    }

    /** Zprávu s podrženým časem posílá krok po podržení. */
    public function messageWindows(array $input): array
    {
        return [];
    }

    /**
     * Lhůta na potvrzení, jakou podržení dostane: po ní Bára čas uvolní, nebo se řemeslníka zeptá.
     *
     * @throws Rejection
     */
    public function mustKnowBy(array $input): array
    {
        $times = AppointmentTimes::of(self::hold($input)->during, Company::current()->timezone);

        return [app(HoldDeadline::class)->expiresAt($times, CarbonImmutable::now())];
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, self::hold($command->input), $command->idempotencyKey);
    }

    /**
     * Podržení, které příkaz z ověřeného vstupu provede. Zakázku vybral model (`offer_appointment`): potvrdí ji, až když kartu
     * schválí řemeslník, a na jeho vlastní úkon se dohody neptáme.
     *
     * @param  array<string, mixed>  $input
     */
    private static function hold(array $input): HoldAppointment
    {
        /** @var array{job_id: string, worker_user_id: string, kind: string, parts: list<array<string, string>>} $input ověřený vstup */
        $parts = IsoTimeRange::listFromFields($input['parts']) ?? [];

        return new HoldAppointment($input['job_id'], $input['worker_user_id'], AppointmentKind::from($input['kind']), $parts, clearOfPending: true, jobProposed: true);
    }
}
