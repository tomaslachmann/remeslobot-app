<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Appointments as DomainAppointments;
use App\Domain\Appointments\Notices\ChangeNotices;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\Calendar\MemberCalendarRows;

/**
 * Harness pro testy termínů (#27): firma s pracovní dobou Po–Pá 8–16 a zaměřením na hodinu,
 * řemeslník, zákazník se zakázkou a příkazy přes {@see DomainAppointments}. Časy jsou v pásmu
 * firmy (Europe/Prague).
 */
final readonly class Appointments
{
    public const string TIMEZONE = 'Europe/Prague';

    public const int SURVEY_MINUTES = 60;

    public function __construct(
        public Company $company,
        public string $workerId,
        public string $customerId,
        public string $jobId,
    ) {}

    /**
     * Firma s kalendářem, řemeslník a zákazník se zakázkou; zákazník má místnost z SMS. S `$workerId` je řemeslníkem
     * už existující člen firmy (vlastník z přihlášení přes API), jinak scéna přidá nového: tah zná řemeslníka jen
     * ve firmě s jediným členem.
     */
    public static function scene(?Company $company = null, string $phone = '777123456', ?string $workerId = null): self
    {
        $company ??= Companies::create('Hájek podlahy');
        if ($workerId === null) {
            $worker = Companies::user();
            Companies::addMember($company, $worker);
            $workerId = $worker->id;
        }
        $hours = [['08:00', '16:00']];
        CompanyActions::run($company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], self::SURVEY_MINUTES, null));
        $customer = Rooms::sms($company, $phone)->senderPersonId ?? throw new \LogicException('Zpráva nepřiřadila zákazníka.');

        return new self($company, $workerId, $customer, Jobs::create($company, $customer));
    }

    /** Druhý zákazník se zakázkou u téhož řemeslníka. */
    public function otherCustomer(string $phone = '602111222'): self
    {
        $customer = Rooms::sms($this->company, $phone)->senderPersonId ?? throw new \LogicException('Zpráva nepřiřadila zákazníka.');

        return new self($this->company, $this->workerId, $customer, Jobs::create($this->company, $customer));
    }

    /**
     * Řádek soukromého kalendáře řemeslníka (`busy_times`, `absences`).
     *
     * @param  array<string, mixed>  $data
     */
    public function calendarRow(string $table, array $data): void
    {
        $membership = CompanyContext::run($this->company->id, fn () => Membership::activeFor($this->workerId)?->id ?? throw new \LogicException('Chybí členství.'));
        MemberCalendarRows::insert($this->company, $membership, $table, $data);
    }

    public static function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, self::TIMEZONE);
    }

    public static function slot(string $local, int $minutes = self::SURVEY_MINUTES): TimeRange
    {
        $start = self::at($local);

        return new TimeRange($start, $start->addMinutes($minutes));
    }

    public function tradesman(): Actor
    {
        return Actor::tradesman($this->company->id, $this->workerId);
    }

    public function assistant(): Actor
    {
        return Actor::assistant($this->company->id);
    }

    /** Parťák v rozhovoru s řemeslníkem, který jedná za něj (#212). */
    public function assistantFor(): Actor
    {
        return Actor::assistantFor($this->company->id, $this->workerId);
    }

    public function customer(): Actor
    {
        return Actor::customerLink($this->company->id, $this->customerId);
    }

    public function system(): Actor
    {
        return Actor::system($this->company->id);
    }

    /** @param list<TimeRange>|TimeRange $during */
    public function hold(Actor $actor, TimeRange|array $during, AppointmentKind $kind = AppointmentKind::Survey): Result
    {
        return self::facade()->hold($actor, $this->jobId, $this->workerId, $kind, is_array($during) ? $during : [$during], self::key());
    }

    /** Podržení, které musí projít; vrátí ID termínu. */
    public function held(Actor $actor, TimeRange $during, AppointmentKind $kind = AppointmentKind::Survey): string
    {
        return self::id($this->hold($actor, $during, $kind));
    }

    /** Scéna firmy, která má uvolňování nepotvrzených termínů zapnuté (#2540); o povolení pro termíny neříká nic. */
    public static function releasing(): self
    {
        $scene = self::scene();
        Rules::activity($scene->company, true, 'unconfirmed_appointments');

        return $scene;
    }

    /** Řemeslník povolí Báře vyřizovat termíny samostatně. */
    public function allowAppointments(): void
    {
        Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    }

    /** Domluvený termín: řemeslník nabídne čas, zákazník ho potvrdí. */
    public function agreed(TimeRange $during): string
    {
        $id = $this->held($this->tradesman(), $during);
        self::ok($this->confirm($this->customer(), $id));

        return $id;
    }

    public function confirm(Actor $actor, string $id): Result
    {
        return self::facade()->confirm($actor, $id, self::key());
    }

    public function propose(Actor $actor, string $id, TimeRange $during): Result
    {
        return self::facade()->propose($actor, $id, [$during], self::key());
    }

    public function decline(Actor $actor, string $id): Result
    {
        return self::facade()->decline($actor, $id, self::key());
    }

    public function release(Actor $actor, string $id): Result
    {
        return self::facade()->release($actor, $id, self::key());
    }

    public function extend(Actor $actor, string $id): Result
    {
        return self::facade()->extend($actor, $id, self::key());
    }

    public function cancel(Actor $actor, string $id): Result
    {
        return self::facade()->cancel($actor, $id, self::key());
    }

    public function load(string $id): Appointment
    {
        return CompanyContext::run($this->company->id, fn () => Appointment::query()->findOrFail($id));
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public function events(string $prefix = 'appointment.'): array
    {
        return CompanyActions::events($this->company, $prefix);
    }

    /**
     * Návrhy k termínům (otázky řemeslníkovi a oznámení nástrojů termínů).
     *
     * @return list<Proposal>
     */
    public function proposals(string $type): array
    {
        return CompanyContext::run($this->company->id, fn () => array_values(Proposal::query()
            ->where('subject_type', 'appointment')->where('type', $type)->orderBy('created_at')->get()->all()));
    }

    /**
     * Věty pro řemeslníka o změnách termínů zakázky scény v pořadí událostí, jak je ukáže složka myšlení a jak mu je
     * řekne Bára (`ChangeNotices`, #231): `[ID termínu, věta]`. Kód sám oznámení nezakládá.
     *
     * @return list<array{string, string}>
     */
    public function changeTexts(): array
    {
        return CompanyContext::run($this->company->id, function (): array {
            $events = app(EventLog::class)->ofJobs(Appointment::AGGREGATE, [$this->jobId], CarbonImmutable::parse('2000-01-01'), 1000);
            $texts = app(ChangeNotices::class)->textsOf($events);

            return array_values(array_map(
                fn (StoredEvent $event): array => [$event->aggregateId, $texts[$event->id]],
                array_filter($events, fn (StoredEvent $event): bool => isset($texts[$event->id])),
            ));
        });
    }

    /** Jedno spuštění plánovače časovačů termínů. */
    public static function timers(): void
    {
        Artisan::call('appointments:timers');
    }

    public static function id(Result $result): string
    {
        $id = $result->data['appointment_id'] ?? null;

        return is_string($id) ? $id : throw new \UnexpectedValueException("Termín nevznikl: {$result->outcome->value} {$result->reason}");
    }

    public static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new \UnexpectedValueException("Příkaz neprošel: {$result->outcome->value} {$result->reason}");
    }

    private static function facade(): DomainAppointments
    {
        return app(DomainAppointments::class);
    }

    private static function key(): string
    {
        return 'test:appointment:'.Str::uuid7();
    }
}
