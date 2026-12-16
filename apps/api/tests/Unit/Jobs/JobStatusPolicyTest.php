<?php

use App\Domain\Actions\Actor;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/*
 * Stavový automat zakázky (ADR 0014): tabulkový test povolených a zakázaných přechodů.
 * Přechod jde jen dopředu, ale přeskočení je povolené; uzavření má vlastní data.
 */

const JOB_POLICY_COMPANY = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0d';

const JOB_POLICY_USER = '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c0e';

it('povolí přechod vpřed, i s přeskočením stavu', function (JobStatus $from, JobStatus $to) {
    expect((new JobStatusPolicy)->allows($from, $to))->toBeTrue();
})->with([
    'poptávka → nabídnuto' => [JobStatus::Enquiry, JobStatus::Quoted],
    'poptávka → domluveno' => [JobStatus::Enquiry, JobStatus::Agreed],
    'poptávka → probíhá' => [JobStatus::Enquiry, JobStatus::InProgress],
    'poptávka → dokončeno' => [JobStatus::Enquiry, JobStatus::Completed],
    'poptávka → ztraceno' => [JobStatus::Enquiry, JobStatus::Lost],
    'nabídnuto → domluveno' => [JobStatus::Quoted, JobStatus::Agreed],
    'nabídnuto → probíhá' => [JobStatus::Quoted, JobStatus::InProgress],
    'nabídnuto → dokončeno' => [JobStatus::Quoted, JobStatus::Completed],
    'nabídnuto → ztraceno' => [JobStatus::Quoted, JobStatus::Lost],
    'domluveno → probíhá' => [JobStatus::Agreed, JobStatus::InProgress],
    'domluveno → dokončeno' => [JobStatus::Agreed, JobStatus::Completed],
    'domluveno → zrušeno' => [JobStatus::Agreed, JobStatus::Cancelled],
    'probíhá → dokončeno' => [JobStatus::InProgress, JobStatus::Completed],
    'probíhá → zrušeno' => [JobStatus::InProgress, JobStatus::Cancelled],
]);

it('odmítne zpátečku, stejný stav, uzavření mimo pravidla i změnu z koncového stavu', function (JobStatus $from, JobStatus $to) {
    expect((new JobStatusPolicy)->allows($from, $to))->toBeFalse();
})->with([
    'poptávka → poptávka' => [JobStatus::Enquiry, JobStatus::Enquiry],
    'poptávka → zrušeno' => [JobStatus::Enquiry, JobStatus::Cancelled],
    'nabídnuto → poptávka' => [JobStatus::Quoted, JobStatus::Enquiry],
    'nabídnuto → zrušeno' => [JobStatus::Quoted, JobStatus::Cancelled],
    'domluveno → poptávka' => [JobStatus::Agreed, JobStatus::Enquiry],
    'domluveno → ztraceno' => [JobStatus::Agreed, JobStatus::Lost],
    'probíhá → domluveno' => [JobStatus::InProgress, JobStatus::Agreed],
    'probíhá → ztraceno' => [JobStatus::InProgress, JobStatus::Lost],
    'dokončeno → probíhá' => [JobStatus::Completed, JobStatus::InProgress],
    'ztraceno → poptávka' => [JobStatus::Lost, JobStatus::Enquiry],
    'zrušeno → domluveno' => [JobStatus::Cancelled, JobStatus::Agreed],
]);

it('přechod s otevřením vrátí ztracenou nebo zrušenou zakázku do otevřeného stavu, dokončenou ne (#2050)', function (JobStatus $from, JobStatus $to, bool $allowed) {
    expect((new JobStatusPolicy)->allows($from, $to, reopening: true))->toBe($allowed);
})->with([
    'ztraceno → nabídnuto' => [JobStatus::Lost, JobStatus::Quoted, true],
    'ztraceno → domluveno' => [JobStatus::Lost, JobStatus::Agreed, true],
    'zrušeno → nabídnuto' => [JobStatus::Cancelled, JobStatus::Quoted, true],
    'zrušeno → domluveno' => [JobStatus::Cancelled, JobStatus::Agreed, true],
    'dokončeno → domluveno' => [JobStatus::Completed, JobStatus::Agreed, false],
    'ztraceno → dokončeno' => [JobStatus::Lost, JobStatus::Completed, false],
    'ztraceno → zrušeno' => [JobStatus::Lost, JobStatus::Cancelled, false],
    'zrušeno → ztraceno' => [JobStatus::Cancelled, JobStatus::Lost, false],
    // Otevřenou zakázku přechod s otevřením posouvá dál jen dopředu.
    'domluveno → nabídnuto' => [JobStatus::Agreed, JobStatus::Quoted, false],
    'poptávka → nabídnuto' => [JobStatus::Enquiry, JobStatus::Quoted, true],
]);

it('přechod s otevřením u otevřené zakázky vede na cílový stav (#2050)', function () {
    $job = new Job(['status' => JobStatus::Quoted]);

    expect((new JobStatusPolicy)->reopeningTarget($job, JobStatus::Agreed))->toBe(JobStatus::Agreed);
});

it('ruční přepis smí i dozadu, ale ne na tentýž stav, z koncového stavu ani do uzavření mimo pravidla', function (JobStatus $from, JobStatus $to, bool $allowed) {
    expect((new JobStatusPolicy)->allowsOverride($from, $to))->toBe($allowed);
})->with([
    'probíhá → poptávka' => [JobStatus::InProgress, JobStatus::Enquiry, true],
    'domluveno → nabídnuto' => [JobStatus::Agreed, JobStatus::Quoted, true],
    'poptávka → dokončeno' => [JobStatus::Enquiry, JobStatus::Completed, true],
    'domluveno → zrušeno' => [JobStatus::Agreed, JobStatus::Cancelled, true],
    'poptávka → poptávka' => [JobStatus::Enquiry, JobStatus::Enquiry, false],
    'poptávka → zrušeno' => [JobStatus::Enquiry, JobStatus::Cancelled, false],
    'probíhá → ztraceno' => [JobStatus::InProgress, JobStatus::Lost, false],
    // Q39 (otevřená otázka zakladatele): zatím zákaz ruční změny koncového stavu.
    'dokončeno → probíhá' => [JobStatus::Completed, JobStatus::InProgress, false],
    'ztraceno → poptávka' => [JobStatus::Lost, JobStatus::Enquiry, false],
    'zrušeno → domluveno' => [JobStatus::Cancelled, JobStatus::Agreed, false],
]);

it('jiný počáteční stav než poptávku smí jen uživatel firmy (i parťák za něj), zákazník a ostatní začínají poptávkou', function (JobStatus $status, Closure $actor, bool $allowed) {
    expect((new JobStatusPolicy)->allowsInitial($status, $actor()))->toBe($allowed);
})->with([
    'uživatel: poptávka' => [JobStatus::Enquiry, fn () => Actor::tradesman(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'uživatel: domluveno' => [JobStatus::Agreed, fn () => Actor::tradesman(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'uživatel: dokončeno' => [JobStatus::Completed, fn () => Actor::tradesman(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'uživatel: ztraceno' => [JobStatus::Lost, fn () => Actor::tradesman(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    // Import starých zakázek přes chat: parťák jedná za uživatele (#212).
    'parťák za uživatele: dokončeno' => [JobStatus::Completed, fn () => Actor::assistantFor(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'parťák za uživatele: domluveno' => [JobStatus::Agreed, fn () => Actor::assistantFor(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'zákazník: poptávka' => [JobStatus::Enquiry, fn () => Actor::customerLink(JOB_POLICY_COMPANY, JOB_POLICY_USER), true],
    'zákazník: domluveno' => [JobStatus::Agreed, fn () => Actor::customerLink(JOB_POLICY_COMPANY, JOB_POLICY_USER), false],
    'zákazník: dokončeno' => [JobStatus::Completed, fn () => Actor::customerLink(JOB_POLICY_COMPANY, JOB_POLICY_USER), false],
    'parťák v rozhovoru se zákazníkem: poptávka' => [JobStatus::Enquiry, fn () => Actor::assistant(JOB_POLICY_COMPANY), true],
    'parťák v rozhovoru se zákazníkem: domluveno' => [JobStatus::Agreed, fn () => Actor::assistant(JOB_POLICY_COMPANY), false],
    'systém: domluveno' => [JobStatus::Agreed, fn () => Actor::system(JOB_POLICY_COMPANY), false],
]);

it('výchozí počáteční stav je poptávka', function () {
    expect((new JobStatusPolicy)->initialStatus())->toBe(JobStatus::Enquiry);
});

it('koncové stavy jsou dokončeno, ztraceno a zrušeno', function (JobStatus $status, bool $terminal) {
    expect((new JobStatusPolicy)->isTerminal($status))->toBe($terminal);
})->with([
    'poptávka' => [JobStatus::Enquiry, false],
    'nabídnuto' => [JobStatus::Quoted, false],
    'domluveno' => [JobStatus::Agreed, false],
    'probíhá' => [JobStatus::InProgress, false],
    'dokončeno' => [JobStatus::Completed, true],
    'ztraceno' => [JobStatus::Lost, true],
    'zrušeno' => [JobStatus::Cancelled, true],
]);

it('důvody patří podle koncového stavu: ztráta a zrušení se nemíchají, omyl patří oběma (#1574)', function () {
    $policy = new JobStatusPolicy;

    expect($policy->requiresCloseReason(JobStatus::Lost))->toBeTrue()
        ->and($policy->requiresCloseReason(JobStatus::Cancelled))->toBeTrue()
        ->and($policy->requiresCloseReason(JobStatus::Completed))->toBeFalse()
        ->and($policy->closeReasons(JobStatus::Lost))->toBe([
            CloseReason::CustomerRejected,
            CloseReason::CustomerUnresponsive,
            CloseReason::Price,
            CloseReason::Other,
            CloseReason::CreatedByMistake,
        ])
        ->and($policy->closeReasons(JobStatus::Cancelled))->toBe([
            CloseReason::CustomerCancelled,
            CloseReason::CompanyCancelled,
            CloseReason::Other,
            CloseReason::CreatedByMistake,
        ])
        ->and($policy->allowsCloseReason(JobStatus::Lost, CloseReason::Price))->toBeTrue()
        ->and($policy->allowsCloseReason(JobStatus::Lost, CloseReason::CompanyCancelled))->toBeFalse()
        ->and($policy->allowsCloseReason(JobStatus::Cancelled, CloseReason::CompanyCancelled))->toBeTrue()
        ->and($policy->allowsCloseReason(JobStatus::Cancelled, CloseReason::CustomerUnresponsive))->toBeFalse();
});

it('otevřené stavy jsou právě ty před dokončením a bez uzavření', function () {
    expect((new JobStatusPolicy)->openStatuses())->toBe([
        JobStatus::Enquiry,
        JobStatus::Quoted,
        JobStatus::Agreed,
        JobStatus::InProgress,
    ]);
});
