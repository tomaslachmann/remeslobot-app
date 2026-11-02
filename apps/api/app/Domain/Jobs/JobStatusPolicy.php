<?php

namespace App\Domain\Jobs;

/**
 * Stavový automat zakázky (ADR 0014). Přechody jsou data, ne větvení: jádro se stavu jen
 * ptá, jestli je přechod povolený a jestli je stav koncový. Automatický přechod jde jen
 * dopředu a nikdy z koncového stavu.
 */
final class JobStatusPolicy
{
    /**
     * Povolené přechody vpřed. Přeskočení stavu je přirozené (schválení nabídky u poptávky
     * ji posune rovnou do „domluveno“); zrušit jde až domluvenou nebo probíhající práci.
     *
     * @var array<string, list<JobStatus>>
     */
    private const array FORWARD = [
        JobStatus::Enquiry->value => [JobStatus::Quoted, JobStatus::Agreed, JobStatus::Lost],
        JobStatus::Quoted->value => [JobStatus::Agreed, JobStatus::Lost],
        JobStatus::Agreed->value => [JobStatus::InProgress, JobStatus::Cancelled],
        JobStatus::InProgress->value => [JobStatus::Completed, JobStatus::Cancelled],
        JobStatus::Completed->value => [],
        JobStatus::Lost->value => [],
        JobStatus::Cancelled->value => [],
    ];

    /** @var list<JobStatus> */
    private const array TERMINAL = [JobStatus::Completed, JobStatus::Lost, JobStatus::Cancelled];

    public function allows(JobStatus $from, JobStatus $to): bool
    {
        return in_array($to, self::FORWARD[$from->value], true);
    }

    public function isTerminal(JobStatus $status): bool
    {
        return in_array($status, self::TERMINAL, true);
    }
}
