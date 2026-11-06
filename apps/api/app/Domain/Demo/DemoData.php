<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Actions\ConfirmAppointment;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Evals\Kinds\Turn\Fixtures\Appointments\AppointmentsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Calendar\CalendarFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Jobs\JobsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\PeopleFixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Jobs\Job;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\Rooms\Inbox;
use App\Support\Database\Transaction;
use App\Support\Database\TransactionLock;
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
        private AppointmentsFixture $appointments,
        private PersonLookup $lookup,
        private DemoPrices $prices,
    ) {}

    /** Trvalá data jednou na firmu, termíny jednou za den v pásmu firmy. */
    public function seed(string $companyId, string $userId): bool
    {
        return Transaction::run(function () use ($companyId, $userId): bool {
            TransactionLock::acquire('demo_seed', $companyId);
            $world = new TurnWorld($companyId, $this->inbox, self::KEY);
            $world->seeds->add('member', $userId);
            $system = Actor::system($companyId);
            if ($this->actions->completed($system, RecordPersonNameForms::class, self::KEY) === null) {
                $this->seedCompany($world, $system, $userId);
            }

            $today = CarbonImmutable::now($world->read(fn () => Company::current()->timezone->name))->startOfDay();
            $key = 'demo:seed:appointments:'.$today->toDateString();
            $jana = $this->personId($world, self::JANA);
            if ($this->actions->completed(Actor::customerLink($companyId, $jana), ConfirmAppointment::class, $key) !== null) {
                return false;
            }
            if ($world->seeds->id('jobs', 0) === null) {
                $world->seeds->add('jobs', $this->jobId($world, $jana, self::VINYL));
                $world->seeds->add('jobs', $this->jobId($world, $this->personId($world, self::PETR), self::TRIM));
            }

            // Poslední potvrzení je značka celé dávky. Při chybě se vrátí celá transakce.
            $this->appointments->prepare([
                ['job' => 0, 'at' => $today->toDateString().' 10:00'],
                ['job' => 1, 'at' => $today->addDay()->toDateString().' 13:00'],
                ['job' => 0, 'at' => $today->addDays(7)->toDateString().' 09:00'],
            ], $key)($world);

            return true;
        });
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
