<?php

use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/*
 * Stavový automat zakázky (ADR 0014): tabulkový test povolených a zakázaných přechodů.
 * Přechod jde jen dopředu, ale přeskočení je povolené; uzavření má vlastní data.
 */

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

it('důvody patří podle koncového stavu: ztráta a zrušení se nemíchají', function () {
    $policy = new JobStatusPolicy;

    expect($policy->requiresCloseReason(JobStatus::Lost))->toBeTrue()
        ->and($policy->requiresCloseReason(JobStatus::Cancelled))->toBeTrue()
        ->and($policy->requiresCloseReason(JobStatus::Completed))->toBeFalse()
        ->and($policy->closeReasons(JobStatus::Lost))->toBe([
            CloseReason::CustomerRejected,
            CloseReason::CustomerUnresponsive,
            CloseReason::Price,
            CloseReason::Other,
        ])
        ->and($policy->closeReasons(JobStatus::Cancelled))->toBe([
            CloseReason::CustomerCancelled,
            CloseReason::CompanyCancelled,
            CloseReason::Other,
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
