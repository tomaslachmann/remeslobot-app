<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Appointments\Appointments;
use App\Domain\Appointments\Booking\HoldDeadline;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Demo\Calendar\RecordDemoCalendar;
use App\Domain\Evals\Kinds\Turn\Fixtures\Calendar\CalendarFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Jobs\JobsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\PeopleFixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Job;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\Rooms\Actions\RecordDemoRoom;
use App\Domain\Rooms\Inbox;
use App\Support\Database\Transaction;
use App\Support\Database\TransactionLock;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use RuntimeException;

/** Místní ukázka pro rozhovor s Bárou. Fixtury zakládají agregáty stejnými akcemi jako eval. */
final readonly class DemoData
{
    private const string KEY = 'demo:seed:v1';

    private const string JANA = '+420777000111';

    private const string PETR = '+420777000222';

    private const string VINYL = 'Pokládka vinylu';

    private const string TRIM = 'Výměna podlahových lišt';

    public function __construct(
        private Actions $actions,
        private Inbox $inbox,
        private CalendarFixture $calendar,
        private PeopleFixture $people,
        private JobsFixture $jobs,
        private Appointments $appointments,
        private PersonLookup $lookup,
        private DemoPrices $prices,
    ) {}

    /** Trvalá data jednou na firmu, termíny, obsazení a nepřítomnost jednou za den v pásmu firmy. */
    public function seed(string $companyId, string $userId): bool
    {
        return Transaction::run(function () use ($companyId, $userId): bool {
            TransactionLock::acquire('demo_seed', $companyId);
            $world = new TurnWorld($companyId, $this->inbox, self::KEY);
            $system = Actor::system($companyId);
            if ($this->actions->completed($system, RecordPersonNameForms::class, self::KEY) === null) {
                $this->seedCompany($world, $system, $userId);
            }
            // Mimo hlídanou dávku: firma, která ukázku už má, místnosti dostane při příštím `demo:seed`.
            $this->seedRooms($world, $system);

            $today = CarbonImmutable::now($world->read(fn () => Company::current()->timezone->name))->startOfDay();
            $key = 'demo:seed:appointments:'.$today->toDateString();
            // Před kontrolou dávky, aby ho dostala i firma, která dnešní termíny už má. Duplicitu zastaví klíč akce.
            $this->seedCalendar($system, $userId, $today, $key.':calendar');
            $jana = $this->personId($world, self::JANA);
            $janaActor = Actor::customerLink($companyId, $jana);
            if ($this->actions->completed($janaActor, ConfirmAppointment::class, $key) !== null) {
                return false;
            }

            $petr = $this->personId($world, self::PETR);
            $vinyl = $world->seeds->id('jobs', 0) ?? $this->jobId($world, $jana, self::VINYL);
            $trim = $world->seeds->id('jobs', 1) ?? $this->jobId($world, $petr, self::TRIM);
            $worker = Actor::tradesman($companyId, $userId);

            // Poslední potvrzení zachovává klíč dříve zasetých dávek. Všechny zápisy drží jedna transakce.
            foreach ([
                [$vinyl, $janaActor, $today->setTime(10, 0), $key.':first'],
                [$trim, Actor::customerLink($companyId, $petr), $today->addDay()->setTime(13, 0), $key.':second'],
                [$vinyl, $janaActor, $today->addDays(7)->setTime(9, 0), $key],
            ] as [$job, $customer, $start, $confirmKey]) {
                $held = $this->appointments->hold(
                    $worker, $job, $userId, AppointmentKind::Survey, [new TimeRange($start, $start->addHour())], $confirmKey.':hold',
                );
                $id = $held->data['appointment_id'] ?? null;
                if (! $held->ok() || ! is_string($id)) {
                    throw new RuntimeException('Ukázkový termín nešlo nabídnout: '.$held->reason);
                }
                $confirmed = $this->appointments->confirm($customer, $id, $confirmKey);
                if (! $confirmed->ok()) {
                    throw new RuntimeException('Ukázkový termín nešlo potvrdit: '.$confirmed->reason);
                }
            }

            return true;
        });
    }

    /**
     * Obsazeno zítra 8–9 a nepřítomnost od pozítří, návrat za pět dní (#603). Zasetá ukázka před 16:00 nabízí čas
     * od zítřka ({@see HoldDeadline::earliestStart()}), takže obsazení posune první nabízený čas a další je až od
     * návratu; po 16:00 se nabízí až od pozítří, kdy je řemeslník pryč, takže první čas je až po návratu. Termíny
     * téže dávky se s nimi nekryjí; termín z dávky dalšího dne do starší nepřítomnosti padnout může
     * (ukázková data). Časy jsou moje rozhodnutí (implementace).
     */
    private function seedCalendar(Actor $system, string $userId, CarbonImmutable $today, string $key): void
    {
        $busy = $today->addDay()->setTime(8, 0);
        $result = $this->actions->run($system, new RecordDemoCalendar(
            $userId, $busy->toIso8601String(), $busy->addHour()->toIso8601String(),
            $today->addDays(2)->toDateString(), $today->addDays(5)->toDateString(),
        ), $key);
        if (! $result->ok()) {
            throw new RuntimeException('Ukázkový kalendář nešlo zapsat: '.$result->reason);
        }
    }

    private function seedCompany(TurnWorld $world, Actor $system, string $userId): void
    {
        if (! $world->read(fn () => CalendarSettings::query()->exists())) {
            $this->calendar->prepare(['hours' => ['08:00', '16:00']])($world);
        }
        $this->people->prepare([
            ['name' => 'Jana Nováková', 'phone' => self::JANA],
            ['name' => 'Petr Dvořák', 'phone' => self::PETR],
        ])($world);
        $this->jobs->prepare([
            ['phone' => self::JANA, 'title' => self::VINYL],
            ['phone' => self::PETR, 'title' => self::TRIM],
        ])($world);
        $this->prices->seed($world, $userId);

        $this->name($world, $system, self::JANA, [
            'short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové',
            'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou',
        ]);
        $this->name($world, $system, self::PETR, [
            'short_name' => 'Dvořák', 'initial' => 'D', 'genitive' => 'Dvořáka',
            'dative' => 'Dvořákovi', 'accusative' => 'Dvořáka', 'instrumental' => 'Dvořákem',
        ], self::KEY);
    }

    /**
     * Zákazník bez místnosti nemá kam psát: odpovědět se dá jen na jeho zprávu (#1187). Každý ukázkový
     * zákazník proto má jednu příchozí SMS z falešného čísla. Zapisuje se bez události příjmu, aby
     * seed nespouštěl tah zákazníka ani podnět ({@see RecordDemoRoom}). Opakování nic nezdvojí.
     */
    private function seedRooms(TurnWorld $world, Actor $system): void
    {
        foreach ([self::JANA, self::PETR] as $phone) {
            $id = 'demo:seed:room:'.$phone;
            $result = $this->actions->run($system, new RecordDemoRoom(
                $this->personId($world, $phone), $id, 'Dobrý den, ozývám se kvůli zakázce.', 'sms',
            ), $id);
            if (! $result->ok()) {
                throw new RuntimeException('Místnost ukázkového zákazníka nešla založit: '.$result->reason);
            }
        }
    }

    private function jobId(TurnWorld $world, string $customer, string $title): string
    {
        $job = $world->read(fn () => Job::query()->where('customer_person_id', $customer)
            ->where('title', $title)->oldest()->orderBy('id')->first());

        return $job->id ?? throw new RuntimeException('Ukázkovou zakázku nejde najít.');
    }

    private function personId(TurnWorld $world, string $phone): string
    {
        try {
            return $world->read(fn () => $this->lookup->byIdentifier('phone', $phone)?->id)
                ?? throw new RuntimeException('Ukázkového zákazníka nejde najít.');
        } catch (InvalidIdentifier $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }
    }

    /** @param array<string, string> $forms */
    private function name(TurnWorld $world, Actor $actor, string $phone, array $forms, ?string $key = null): void
    {
        $result = $this->actions->run($actor, new RecordPersonNameForms($this->personId($world, $phone), $forms), $key);
        if (! $result->ok()) {
            throw new RuntimeException('Tvary ukázkového jména se nepodařilo zapsat: '.$result->reason);
        }
    }
}
