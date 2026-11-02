<?php

use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use Tests\Support\CheckConstraints;

/*
 * CHECKy zakázky mají v migraci zmrazený seznam. Když se výčet nebo politika v kódu změní,
 * tenhle test připomene novou migraci CHECKu.
 */

it('hodnoty v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    expect(CheckConstraints::values($constraint))->toEqualCanonicalizing($values);
})->with([
    'stav' => fn () => ['jobs_status_check', array_column(JobStatus::cases(), 'value')],
    'důvod uzavření' => fn () => ['jobs_close_reason_check', array_column(CloseReason::cases(), 'value')],
    'stavy s povinným důvodem' => fn () => ['jobs_close_reason_required_check', closingStatuses()],
    'stavy s poznámkou k uzavření' => fn () => ['jobs_close_note_check', closingStatuses()],
]);

/**
 * @return list<string>
 */
function closingStatuses(): array
{
    $policy = new JobStatusPolicy;

    return array_values(array_map(
        fn (JobStatus $status) => $status->value,
        array_filter(JobStatus::cases(), $policy->requiresCloseReason(...)),
    ));
}
