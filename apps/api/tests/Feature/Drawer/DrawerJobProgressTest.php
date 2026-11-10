<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\JobStatus;
use Carbon\CarbonImmutable;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Šev 1 (#949): průběh a ztlumení řádku i detailu zakázky. Průběh se počítá ze všech domluvených
 * termínů zakázky v kalendáři firmy, bez ohledu na to, kdo jede, ve dnech firmy v jejím pásmu;
 * ztlumená je nabídka, na kterou zákazník 14 dní nenapsal (zakladatel 10. 11. 2026).
 */

const DRAWER_PROGRESS_PHONE = '+420777000121';

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 09:00'));
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->customer = People::create($this->firm, 'Jana Horáková', DRAWER_PROGRESS_PHONE);
    $hours = [['08:00', '16:00']];
    CompanyActions::run($this->firm, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
});

/** Domluvený termín zakázky u člena `$worker`: řemeslník nabídne části, zákazník je potvrdí. */
function drawerProgressAgreed(mixed $test, string $job, string $worker, array $parts, AppointmentKind $kind = AppointmentKind::Survey): void
{
    $calendar = new Appointments($test->firm, $worker, $test->customer, $job);
    Appointments::ok($calendar->confirm($calendar->customer(), Appointments::id($calendar->hold($calendar->tradesman(), $parts, $kind))));
}

/** Řádek zakázky z výpisu a její detail. */
function drawerProgressJob(mixed $test, string $job): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records?kind=jobs")->assertOk();
    $read = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/records/jobs/{$job}")->assertOk();
    ApiContract::matches($list, 'GET', '/companies/{company}/drawer/records');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/jobs/{job}');

    return [collect($list->json('items'))->firstWhere('address', "jobs/{$job}")['job'], $read];
}

it('průběh je ze všech domluvených termínů zakázky i kolegy: kolikátý den z kolika a kdy se pokračuje, v řádku i detailu stejně', function () {
    $job = Jobs::create($this->firm, $this->customer, 'Pokládka vinylu');
    $colleague = Companies::user();
    Companies::addMember($this->firm, $colleague);
    drawerProgressAgreed($this, $job, $colleague->id, [Appointments::slot('2026-11-11 09:00')]);
    drawerProgressAgreed($this, $job, $this->user->id, [
        Appointments::slot('2026-11-16 08:00', 420), Appointments::slot('2026-11-17 08:00', 420), Appointments::slot('2026-11-18 08:00', 420),
    ], AppointmentKind::Work);
    expect(Jobs::run($this->firm, new AdvanceJobStatus($job, JobStatus::InProgress))->ok())->toBeTrue();

    $before = drawerProgressJob($this, $job);
    $this->travelTo(Appointments::at('2026-11-17 18:00'));
    [$row, $read] = drawerProgressJob($this, $job);
    $this->travelTo(Appointments::at('2026-11-18 16:00'));
    [$last] = drawerProgressJob($this, $job);

    expect($before[0]['progress'])->toBe(['day' => 0, 'days' => 4, 'next_at' => '2026-11-11T09:00:00+01:00'])
        ->and($row['progress'])->toBe(['day' => 3, 'days' => 4, 'next_at' => '2026-11-18T08:00:00+01:00'])
        ->and($read->json('progress'))->toBe($row['progress'])
        ->and($last['progress'])->toBe(['day' => 4, 'days' => 4, 'next_at' => null]);
});

it('bez domluveného termínu průběh není; nabídnutá zakázka se zaměřením ho má, uzavřená ne', function () {
    $bare = Jobs::create($this->firm, $this->customer, 'Plot');
    $quoted = Jobs::create($this->firm, $this->customer, 'Podlaha 2026');
    $done = Jobs::create($this->firm, $this->customer, 'Koupelna 2024');
    drawerProgressAgreed($this, $quoted, $this->user->id, [Appointments::slot('2026-11-11 09:00')]);
    drawerProgressAgreed($this, $done, $this->user->id, [Appointments::slot('2026-11-12 09:00')]);
    expect(Jobs::run($this->firm, new AdvanceJobStatus($quoted, JobStatus::Quoted))->ok())->toBeTrue();
    $this->travelTo(Appointments::at('2026-11-13 09:00'));
    expect(Jobs::run($this->firm, new AdvanceJobStatus($done, JobStatus::Completed))->ok())->toBeTrue();

    expect(drawerProgressJob($this, $bare)[0]['progress'])->toBeNull()
        ->and(drawerProgressJob($this, $quoted)[0]['progress'])->toBe(['day' => 1, 'days' => 1, 'next_at' => null])
        ->and(drawerProgressJob($this, $done)[0]['progress'])->toBeNull()
        ->and(drawerProgressJob($this, $done)[1]->json('progress'))->toBeNull();
});

it('dny průběhu jsou dny firmy v jejím pásmu: dvě návštěvy téhož dne v Praze jsou v Aucklandu dva dny', function () {
    $job = Jobs::create($this->firm, $this->customer, 'Obhlídka kuchyně');
    drawerProgressAgreed($this, $job, $this->user->id, [Appointments::slot('2026-11-11 08:00')]);
    drawerProgressAgreed($this, $job, $this->user->id, [Appointments::slot('2026-11-11 15:00')]);

    [$prague] = drawerProgressJob($this, $job);
    CompanyActions::run($this->firm, new SetRawTimezone('Pacific/Auckland'));
    [$auckland] = drawerProgressJob($this, $job);

    expect($prague['progress'])->toBe(['day' => 0, 'days' => 1, 'next_at' => '2026-11-11T08:00:00+01:00'])
        ->and($auckland['progress'])->toBe(['day' => 0, 'days' => 2, 'next_at' => '2026-11-11T20:00:00+13:00']);
});

it('nabídka bez odpovědi je ztlumená až po 14 dnech; jakákoli zpráva zákazníka po nabídce ztlumení ruší', function () {
    $silent = Jobs::create($this->firm, $this->customer, 'Podlaha 2026');
    $answering = People::create($this->firm, 'Petr Svoboda', '+420777000122');
    $answered = Jobs::create($this->firm, $answering, 'Terasa');
    foreach ([$silent, $answered] as $job) {
        expect(Jobs::run($this->firm, new AdvanceJobStatus($job, JobStatus::Quoted))->ok())->toBeTrue();
    }
    Rooms::sms($this->firm, '+420777000122', 'Ještě si to rozmyslím.');

    // Čas nabídky i zprávy dávají hodiny databáze, proto se dny počítají od vráceného času nabídky.
    // Dny jsou kalendářní dny firmy: přes změnu času má den 23 nebo 25 hodin.
    [$fresh] = drawerProgressJob($this, $silent);
    $quotedAt = CarbonImmutable::parse($fresh['quoted_at'])->setTimezone($this->firm->timezone->name);
    $this->travelTo($quotedAt->addDays(13));
    [$thirteen] = drawerProgressJob($this, $silent);
    $this->travelTo($quotedAt->addDays(14)->addSecond());
    [$fourteen, $read] = drawerProgressJob($this, $silent);
    [$replied] = drawerProgressJob($this, $answered);

    expect($fresh)->toMatchArray(['muted' => false, 'sentence' => 'waiting_on_customer'])
        ->and($thirteen)->toMatchArray(['quoted_at' => $fresh['quoted_at'], 'muted' => false])
        ->and($fourteen)->toMatchArray(['quoted_at' => $fresh['quoted_at'], 'muted' => true, 'sentence' => 'waiting_on_customer'])
        ->and($read->json('muted'))->toBeTrue()
        ->and($replied)->toMatchArray(['muted' => false]);
});

it('zakázka, která nabídnutá není, čas nabídky ani ztlumení nemá', function () {
    $job = Jobs::create($this->firm, $this->customer, 'Plot');
    $this->travel(30)->days();

    expect(drawerProgressJob($this, $job)[0])->toMatchArray(['quoted_at' => null, 'muted' => false]);
});

it('firma A průběh ani ztlumení z firmy B nevidí: termíny cizí zakázky se do jejího řádku nedostanou', function () {
    $mine = Jobs::create($this->firm, $this->customer, 'Podlaha 2026');
    ['company' => $foreign] = CompanyDetailsApi::owner($this);
    $theirs = Appointments::scene(Companies::find($foreign));
    Appointments::ok($theirs->confirm($theirs->customer(), $theirs->held($theirs->tradesman(), Appointments::slot('2026-11-11 09:00'))));

    $rows = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records?kind=jobs")->assertOk();

    expect($rows->json('items.*.address'))->toBe(["jobs/{$mine}"])
        ->and($rows->json('items.0.job.progress'))->toBeNull();
    $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records/jobs/{$theirs->jobId}")->assertNotFound();
});
