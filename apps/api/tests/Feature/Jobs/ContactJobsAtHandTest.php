<?php

use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RemoveJobContact;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Které zakázky kontaktní osoby jsou souběžné (#137, zakladatel 30. 12. 2026: „pokud jsou ty zakazky nejak soubezne, tak se
 * zepta, ale pokud je nejaka uz hotova nebo dlouho v budoucnu tak sama ví“), když patří různým zákazníkům. Dnes je
 * 9. 11. 2026 10:00. Druhá zakázka je vždy otevřená poptávka bez termínu, takže se počítá.
 *
 * | První zakázka | Zpráva |
 * |---|---|
 * | otevřená bez termínu, s termínem do 30 dnů, s minulým termínem | otázka |
 * | otevřená, první termín za víc než 30 dní | druhému zákazníkovi |
 * | totéž, ale poslední návštěva byla před méně než 30 dny, nebo je už v práci | otázka |
 * | vzdálený termín je zrušený | otázka (termín neplatí) |
 * | dokončená před 30 dny a méně | otázka: může reklamovat |
 * | dokončená dřív | druhému zákazníkovi |
 * | ztracená, zrušená | druhému zákazníkovi |
 * | čerstvě dokončená, její zákazník je vymazaný | druhému zákazníkovi |
 * | vzdálený termín a jen dávná návštěva | druhému zákazníkovi |
 * | obě dávno dokončené | otázka na obě: není z čeho rozhodnout |
 * | kontaktní osoba v režimu „mluvím jen já“ | do její místnosti bez otázky |
 */

const AT_HAND_CONTACT = '+420602111222';

beforeEach(function () {
    Outbound::at('2026-08-03 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->contact = People::create($this->company, 'Jana Nováková', AT_HAND_CONTACT, roles: []);
    $this->other = People::create($this->company, 'Petr Dvořák', '+420777999888');
    $this->otherJob = Jobs::create($this->company, $this->other, 'Podlaha Dvořák');
    foreach ([$this->scene->jobId, $this->otherJob] as $job) {
        expect(Jobs::run($this->company, new AddJobContact($job, $this->contact))->ok())->toBeTrue();
    }
    $this->status = function (string $job, JobStatus $status, ?CloseReason $reason = null): void {
        $result = Jobs::asTradesman($this->company, new OverrideJobStatus($job, $status, Jobs::load($this->company, $job)->version, $reason));
        expect($result->ok())->toBeTrue((string) $result->reason);
    };
    // Čí je místnost zprávy, která přijde 9. 11. 2026, a mezi kterými zakázkami se má řemeslník rozhodnout.
    $this->receive = function (): array {
        Outbound::at('2026-11-09 10:00');
        $received = Rooms::sms($this->company, AT_HAND_CONTACT, 'Kdy přijedete?');
        $ask = CompanyContext::run($this->company->id, fn () => app(InboundRoutes::class)->jobsToAsk($this->contact));

        return [Rooms::room($this->company, (string) $received->roomId)->person_id, $ask, Rooms::message($this->company, (string) $received->messageId)->awaits_job_choice];
    };
});

afterEach(fn () => Outbound::resetClock());

it('souběžné zakázky: zpráva čeká na otázku v místnosti kontaktní osoby', function (Closure $arrange) {
    $arrange->call($this);

    expect(($this->receive)())->toBe([$this->contact, [$this->scene->jobId, $this->otherJob], true]);
})->with([
    'bez termínu' => [fn () => null],
    'termín přesně za 30 dní' => [fn () => $this->scene->agreed(Appointments::slot('2026-12-09 10:00'))],
    'jen dávno minulý termín, práce pořád otevřená' => [fn () => $this->scene->agreed(Appointments::slot('2026-08-04 10:00'))],
    'vzdálený termín, ale návštěva byla před 28 dny' => [function () {
        $this->scene->agreed(Appointments::slot('2026-10-12 10:00'));
        $this->scene->agreed(Appointments::slot('2027-02-01 10:00'));
    }],
    'vzdálený termín, ale zakázka už běží' => [function () {
        $this->scene->agreed(Appointments::slot('2027-02-01 10:00'));
        ($this->status)($this->scene->jobId, JobStatus::InProgress);
    }],
    'vzdálený termín je odmítnutý' => [fn () => Appointments::ok($this->scene->decline($this->scene->customer(), $this->scene->held($this->scene->tradesman(), Appointments::slot('2027-02-01 10:00'))))],
    'dokončená přesně před 30 dny' => [function () {
        Outbound::at('2026-10-10 11:00');
        ($this->status)($this->scene->jobId, JobStatus::Completed);
    }],
]);

it('zbude-li jediná zakázka, zpráva jde rovnou jejímu zákazníkovi', function (Closure $arrange) {
    $arrange->call($this);

    expect(($this->receive)())->toBe([$this->other, [], false]);
})->with([
    'první termín za víc než 30 dní' => [fn () => $this->scene->agreed(Appointments::slot('2026-12-10 10:00'))],
    'vzdálený termín a jen dávná návštěva' => [function () {
        $this->scene->agreed(Appointments::slot('2026-08-04 10:00'));
        $this->scene->agreed(Appointments::slot('2027-02-01 10:00'));
    }],
    'vzdálený termín čeká na zákazníka' => [fn () => $this->scene->held($this->scene->tradesman(), Appointments::slot('2027-02-01 10:00'))],
    'dokončená před víc než 30 dny' => [function () {
        Outbound::at('2026-10-09 10:00');
        ($this->status)($this->scene->jobId, JobStatus::Completed);
    }],
    'ztracená' => [fn () => ($this->status)($this->scene->jobId, JobStatus::Lost, CloseReason::Price)],
    'zrušená' => [function () {
        ($this->status)($this->scene->jobId, JobStatus::Agreed);
        ($this->status)($this->scene->jobId, JobStatus::Cancelled, CloseReason::CustomerCancelled);
    }],
    'čerstvě dokončená, ale její zákazník je vymazaný' => [function () {
        Outbound::at('2026-11-08 10:00');
        ($this->status)($this->scene->jobId, JobStatus::Completed);
        $erased = Jobs::asTradesman($this->company, new ErasePerson(Jobs::load($this->company, $this->scene->jobId)->customer_person_id));
        expect($erased->ok())->toBeTrue((string) $erased->reason);
    }],
]);

it('když nezbude žádná, ptá se na všechny kromě založených omylem', function () {
    foreach ([$this->scene->jobId, $this->otherJob] as $job) {
        ($this->status)($job, JobStatus::Completed);
    }
    $mistake = Jobs::create($this->company, $this->other, 'Omyl');
    Jobs::run($this->company, new AddJobContact($mistake, $this->contact));
    ($this->status)($mistake, JobStatus::Lost, CloseReason::CreatedByMistake);

    expect(($this->receive)())->toBe([$this->contact, [$this->scene->jobId, $this->otherJob], true]);
});

it('v režimu „mluvím jen já“ se neptá: zpráva patří do místnosti kontaktní osoby tak jako tak', function () {
    Outbound::silent($this->company, $this->contact);

    [$owner, , $awaits] = ($this->receive)();

    expect([$owner, $awaits])->toBe([$this->contact, false]);
});

it('jediný zákazník: jeho místnost i u dávno dokončené zakázky', function () {
    ($this->status)($this->otherJob, JobStatus::Completed);
    Jobs::run($this->company, new RemoveJobContact($this->scene->jobId, $this->contact));

    expect(($this->receive)())->toBe([$this->other, [], false]);
});

it('cizí firma do rozhodnutí nevstupuje', function () {
    $foreign = Companies::create('Malba Svoboda');
    $theirs = People::create($foreign, 'Jana Nováková', AT_HAND_CONTACT, roles: []);

    expect(CompanyContext::run($foreign->id, fn () => app(InboundRoutes::class)->jobsToAsk($theirs)))->toBe([])
        ->and(CompanyContext::run($foreign->id, fn () => app(InboundRoutes::class)->jobsToAsk($this->contact)))->toBe([]);
});
