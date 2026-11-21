<?php

use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\JobStatus;
use App\Domain\Rooms\ReceivedMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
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

/**
 * Zpráva zákazníka `$message` dostane čas `$at` místo času zápisu. Hodiny databáze hlídají jen
 * zápis nové zprávy; test běží v transakci, proto v akci téže firmy, ne pod vlastníkem.
 */
function drawerProgressWrittenAt(mixed $test, ReceivedMessage $message, string $at): void
{
    CompanyActions::run($test->firm, new RunStatement('update room_messages set created_at = ? where id = ?', [$at, $message->messageId]));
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

it('nabídka bez odpovědi je ztlumená až po 14 dnech; zpráva zákazníka po nabídce ztlumení ruší, zpráva před nabídkou ne', function () {
    $silent = Jobs::create($this->firm, $this->customer, 'Podlaha 2026');
    $answered = Jobs::create($this->firm, People::create($this->firm, 'Petr Svoboda', '+420777000122'), 'Terasa');
    $early = Jobs::create($this->firm, People::create($this->firm, 'Eva Malá', '+420777000123'), 'Plot');
    foreach ([$silent, $answered, $early] as $job) {
        expect(Jobs::run($this->firm, new AdvanceJobStatus($job, JobStatus::Quoted))->ok())->toBeTrue();
    }
    // Zprávy dostanou výslovný čas minutu po nabídce, nebo před ní, ne čas zápisu.
    $minute = fn (string $job, int $minutes): string => CarbonImmutable::parse(drawerProgressJob($this, $job)[0]['quoted_at'])->addMinutes($minutes)->toIso8601String();
    drawerProgressWrittenAt($this, Rooms::sms($this->firm, '+420777000122', 'Ještě si to rozmyslím.'), $minute($answered, 1));
    drawerProgressWrittenAt($this, Rooms::sms($this->firm, '+420777000123', 'Kdy byste mohl přijet?'), $minute($early, -1));

    // Čas nabídky dávají hodiny databáze (v testu začátek transakce, s mikrosekundami; API ho vrací
    // na sekundy), proto se dny počítají od `now()`. Dny jsou kalendářní dny firmy: přes změnu času má
    // den 23 nebo 25 hodin.
    [$fresh] = drawerProgressJob($this, $silent);
    $quotedAt = CarbonImmutable::parse((string) DB::scalar('select now()'))->setTimezone($this->firm->timezone->name);
    $this->travelTo($quotedAt->addDays(13));
    [$thirteen] = drawerProgressJob($this, $silent);
    // Přesně 14 dní po nabídce už ztlumená je.
    $this->travelTo($quotedAt->addDays(14));
    [$fourteen, $read] = drawerProgressJob($this, $silent);
    $this->travelTo($quotedAt->addDays(15));

    expect($fresh)->toMatchArray(['muted' => false, 'sentence' => 'waiting_on_customer'])
        ->and($thirteen)->toMatchArray(['quoted_at' => $fresh['quoted_at'], 'muted' => false])
        ->and($fourteen)->toMatchArray(['quoted_at' => $fresh['quoted_at'], 'muted' => true, 'sentence' => 'waiting_on_customer'])
        ->and($read->json('muted'))->toBeTrue()
        ->and(drawerProgressJob($this, $answered)[0])->toMatchArray(['muted' => false])
        ->and(drawerProgressJob($this, $early)[0])->toMatchArray(['muted' => true]);
});

it('rozhoduje poslední zpráva zákazníka: starší před nabídkou ztlumení nevrátí, ať přišla dřív, nebo se zapsala později', function () {
    $job = fn (string $name, string $phone): string => Jobs::create($this->firm, People::create($this->firm, $name, $phone), 'Terasa');
    $jobs = ['in_order' => $job('Petr Svoboda', '+420777000122'), 'reversed' => $job('Eva Malá', '+420777000123')];
    foreach ($jobs as $quoted) {
        expect(Jobs::run($this->firm, new AdvanceJobStatus($quoted, JobStatus::Quoted))->ok())->toBeTrue();
    }
    $quotedAt = CarbonImmutable::parse(drawerProgressJob($this, $jobs['in_order'])[0]['quoted_at']);
    $at = fn (int $minutes): string => $quotedAt->addMinutes($minutes)->toIso8601String();
    // Petr napsal před nabídkou a znovu po ní; Evina zpráva po nabídce se zapsala dřív než ta před ní.
    foreach (['+420777000122' => [-1, 1], '+420777000123' => [1, -1]] as $phone => $minutes) {
        foreach ($minutes as $minute) {
            drawerProgressWrittenAt($this, Rooms::sms($this->firm, $phone, 'Ještě se ozvu.'), $at($minute));
        }
    }
    $this->travelTo($quotedAt->addDays(15));

    expect(array_map(fn (string $quoted) => drawerProgressJob($this, $quoted)[0]['muted'], $jobs))->toBe(['in_order' => false, 'reversed' => false]);
});

it('zpráva milisekundu po nabídce ztlumení ruší, milisekundu před ní ne: čas nabídky se nezaokrouhlí (#1294)', function () {
    $job = fn (string $name, string $phone): string => Jobs::create($this->firm, People::create($this->firm, $name, $phone), 'Terasa');
    $jobs = ['after' => $job('Petr Svoboda', '+420777000122'), 'before' => $job('Eva Malá', '+420777000123')];
    foreach ($jobs as $quoted) {
        expect(Jobs::run($this->firm, new AdvanceJobStatus($quoted, JobStatus::Quoted))->ok())->toBeTrue();
    }
    // Čas nabídky je začátek transakce testu s mikrosekundami, ne čas vrácený API (ten má sekundy).
    $quotedAt = CarbonImmutable::parse((string) DB::scalar('select now()'));
    drawerProgressWrittenAt($this, Rooms::sms($this->firm, '+420777000122', 'Děkuji, beru.'), $quotedAt->addMilliseconds(1)->format('Y-m-d H:i:s.uP'));
    drawerProgressWrittenAt($this, Rooms::sms($this->firm, '+420777000123', 'Kdy byste mohl přijet?'), $quotedAt->subMilliseconds(1)->format('Y-m-d H:i:s.uP'));
    $this->travelTo($quotedAt->addDays(15));

    expect(array_map(fn (string $quoted) => drawerProgressJob($this, $quoted)[0]['muted'], $jobs))->toBe(['after' => false, 'before' => true]);
});

it('zakázka založená a nabídnutá až po týdnu: 14 dní běží od nabídky, ne od vzniku', function () {
    // Čas nabídky dávají hodiny databáze (v testu začátek transakce), vznik zakázky hodiny aplikace.
    $now = CarbonImmutable::parse((string) DB::scalar('select now()'));
    $this->travelTo($now->subDays(7));
    $job = Jobs::create($this->firm, $this->customer, 'Podlaha 2026');
    $this->travelTo($now);
    expect(Jobs::run($this->firm, new AdvanceJobStatus($job, JobStatus::Quoted))->ok())->toBeTrue();

    [, $read] = drawerProgressJob($this, $job);
    $quotedAt = $now;
    $this->travelTo($quotedAt->addDays(8));
    [$week] = drawerProgressJob($this, $job);
    $this->travelTo($quotedAt->addDays(14));
    [$fortnight] = drawerProgressJob($this, $job);

    expect(CarbonImmutable::parse($read->json('created_at'))->diffInDays($quotedAt))->toBeGreaterThanOrEqual(6.9)
        ->and($week['muted'])->toBeFalse()
        ->and($fortnight['muted'])->toBeTrue();
});

it('zakázka založená rovnou jako nabídnutá: 14 dní od vzniku jsou dny firmy, přes změnu času o hodinu víc', function () {
    // 20. 10. je v Praze letní čas (+02:00), 3. 11. zimní (+01:00): 14 dní firmy je 337 hodin.
    $this->travelTo(Appointments::at('2026-10-20 10:00'));
    $job = CompanyActions::string(Jobs::asTradesman($this->firm, new CreateJob($this->customer, 'Plot', status: JobStatus::Quoted))->data['job_id'] ?? null, 'Akce nevrátila ID zakázky.');
    $this->travelTo(Appointments::at('2026-11-03 09:30'));
    [$hourBefore] = drawerProgressJob($this, $job);
    $this->travelTo(Appointments::at('2026-11-03 10:00'));
    [$fortnight] = drawerProgressJob($this, $job);

    expect($hourBefore)->toMatchArray(['quoted_at' => '2026-10-20T10:00:00+02:00', 'muted' => false])
        ->and($fortnight['muted'])->toBeTrue();
});

it('počet dotazů výpisu nezávisí na tom, kolik nabídnutých zakázek na stránce je a kolik zákazníků odpovědělo', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer/records?kind=jobs")->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $quoted = function (string $name, string $phone, string $title): void {
        expect(Jobs::run($this->firm, new AdvanceJobStatus(Jobs::create($this->firm, People::create($this->firm, $name, $phone), $title), JobStatus::Quoted))->ok())->toBeTrue();
        Rooms::sms($this->firm, $phone, 'Děkuji, ozvu se.');
    };
    $quoted('Petr Svoboda', '+420777000122', 'Terasa');
    $one = $queries();
    $quoted('Eva Malá', '+420777000123', 'Plot');
    $quoted('Jan Dvořák', '+420777000124', 'Koupelna');

    expect($queries())->toBe($one);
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
