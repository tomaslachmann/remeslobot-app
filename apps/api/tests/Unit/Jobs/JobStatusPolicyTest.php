<?php

use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;

/*
 * Stavový automat zakázky (ADR 0014): tabulkový test povolených a zakázaných přechodů.
 */

it('povolí automatický přechod vpřed, i s přeskočením stavu', function (JobStatus $from, JobStatus $to) {
    expect((new JobStatusPolicy)->allows($from, $to))->toBeTrue();
})->with([
    'poptávka → nabídnuto' => [JobStatus::Enquiry, JobStatus::Quoted],
    'poptávka → domluveno' => [JobStatus::Enquiry, JobStatus::Agreed],
    'poptávka → ztraceno' => [JobStatus::Enquiry, JobStatus::Lost],
    'nabídnuto → domluveno' => [JobStatus::Quoted, JobStatus::Agreed],
    'nabídnuto → ztraceno' => [JobStatus::Quoted, JobStatus::Lost],
    'domluveno → probíhá' => [JobStatus::Agreed, JobStatus::InProgress],
    'domluveno → zrušeno' => [JobStatus::Agreed, JobStatus::Cancelled],
    'probíhá → dokončeno' => [JobStatus::InProgress, JobStatus::Completed],
    'probíhá → zrušeno' => [JobStatus::InProgress, JobStatus::Cancelled],
]);

it('odmítne přeskok, zpátečku, zrušení před domluvou i změnu z koncového stavu', function (JobStatus $from, JobStatus $to) {
    expect((new JobStatusPolicy)->allows($from, $to))->toBeFalse();
})->with([
    'poptávka → probíhá' => [JobStatus::Enquiry, JobStatus::InProgress],
    'poptávka → dokončeno' => [JobStatus::Enquiry, JobStatus::Completed],
    'poptávka → zrušeno' => [JobStatus::Enquiry, JobStatus::Cancelled],
    'nabídnuto → probíhá' => [JobStatus::Quoted, JobStatus::InProgress],
    'nabídnuto → dokončeno' => [JobStatus::Quoted, JobStatus::Completed],
    'domluveno → dokončeno' => [JobStatus::Agreed, JobStatus::Completed],
    'domluveno → ztraceno' => [JobStatus::Agreed, JobStatus::Lost],
    'probíhá → ztraceno' => [JobStatus::InProgress, JobStatus::Lost],
    'probíhá → domluveno' => [JobStatus::InProgress, JobStatus::Agreed],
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
