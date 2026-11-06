<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Evals\Kinds\Turn\Fixtures\Appointments\AppointmentsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Calendar\CalendarFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Jobs\JobsFixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\People\PeopleFixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\Rooms\Inbox;
use App\Support\Database\Transaction;
use App\Support\Database\TransactionLock;
use RuntimeException;

/** Místní ukázka pro rozhovor s Bárou. Fixtury zakládají agregáty stejnými akcemi jako eval. */
final readonly class DemoData
{
    private const string KEY = 'demo:seed:v1';

    private const string JANA = '+420777000111';

    private const string PETR = '+420777000222';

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

    /** Založí ukázku jednou na firmu. Klíč poslední akce je zároveň potvrzením celé transakce. */
    public function seed(string $companyId, string $userId): bool
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('Ukázková data lze založit jen v APP_ENV=local.');
        }

        return Transaction::run(function () use ($companyId, $userId): bool {
            TransactionLock::acquire('demo_seed', $companyId);
            $system = Actor::system($companyId);
            if ($this->actions->completed($system, RecordPersonNameForms::class, self::KEY) !== null) {
                return false;
            }

            $world = new TurnWorld($companyId, $this->inbox, self::KEY);
            $world->seeds->add('member', $userId);
            if (! $world->read(fn () => CalendarSettings::query()->exists())) {
                $this->calendar->prepare(['hours' => ['08:00', '16:00']])($world);
            }
            $this->people->prepare([
                ['name' => 'Jana Nováková', 'phone' => self::JANA],
                ['name' => 'Petr Dvořák', 'phone' => self::PETR],
            ])($world);
            $this->jobs->prepare([
                ['phone' => self::JANA, 'title' => 'Pokládka vinylu'],
                ['phone' => self::PETR, 'title' => 'Výměna podlahových lišt'],
            ])($world);
            $this->appointments->prepare([
                ['job' => 0, 'at' => 'today 10:00'],
                ['job' => 1, 'at' => 'tomorrow 13:00'],
                ['job' => 0, 'at' => '+7 days 09:00'],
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

            return true;
        });
    }

    /** @param array<string, string> $forms */
    private function name(TurnWorld $world, Actor $actor, string $phone, array $forms, ?string $key = null): void
    {
        try {
            $id = $world->read(fn () => $this->lookup->byIdentifier('phone', $phone)?->id)
                ?? throw new RuntimeException('Ukázkového zákazníka nejde najít.');
        } catch (InvalidIdentifier $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }
        $result = $this->actions->run($actor, new RecordPersonNameForms($id, $forms), $key);
        if (! $result->ok()) {
            throw new RuntimeException('Tvary ukázkového jména se nepodařilo zapsat: '.$result->reason);
        }
    }
}
