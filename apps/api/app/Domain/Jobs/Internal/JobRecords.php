<?php

namespace App\Domain\Jobs\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobContactRemoved;
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobSource;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Person;

/**
 * Zápisy do agregátu zakázky, společné pro akce modulu. Každý zápis zaznamená svou událost
 * a posune verzi agregátu.
 */
final class JobRecords
{
    public static function create(
        ActionContext $context,
        Person $customer,
        string $title,
        ?JobSite $site,
        JobSource $source,
        ?string $roomId,
    ): Job {
        $job = Job::query()->create([
            'customer_person_id' => $customer->id,
            'room_id' => $roomId,
            'title' => $title,
            'job_site_address' => $site?->address,
            'status' => JobStatus::Enquiry,
            'status_overridden' => false,
            'close_reason' => null,
            'close_note' => null,
            'source_channel' => $source,
            'version' => 1,
        ]);

        $context->record(JobCreated::class, $job->id, [
            'customer_person_id' => $customer->id,
            'room_id' => $roomId,
            'status' => JobStatus::Enquiry->value,
            'source_channel' => $source->value,
        ]);

        return $job;
    }

    /**
     * Zapíše nový stav. O povolení přechodu rozhoduje volající ({@see JobStatusPolicy}),
     * tady se hlídá jen to, co plyne ze stavu samotného: důvod u ztracené a zrušené zakázky.
     *
     * @return array{job_id: string, status: string, version: int, overridden: bool}
     */
    public static function transition(
        ActionContext $context,
        Job $job,
        JobStatus $status,
        bool $overridden,
        ?CloseReason $closeReason,
        ?string $closeNote,
    ): array {
        $closing = $status === JobStatus::Lost || $status === JobStatus::Cancelled;

        if ($closing && $closeReason === null) {
            throw new Rejection('close_reason_required', 'Ztracená nebo zrušená zakázka musí mít důvod.');
        }
        if (! $closing && ($closeReason !== null || trim((string) $closeNote) !== '')) {
            throw new Rejection('close_reason_not_allowed', 'Důvod uzavření patří jen ztracené nebo zrušené zakázce.');
        }

        $previous = $job->status;
        $note = $closing ? trim((string) $closeNote) : '';

        $job->fill([
            'status' => $status,
            'status_overridden' => $overridden,
            'close_reason' => $closing ? $closeReason : null,
            'close_note' => $note === '' ? null : $note,
        ]);
        AggregateVersion::advance($job, $job->version);
        $job->save();

        $context->record(JobStatusChanged::class, $job->id, [
            'previous_status' => $previous->value,
            'status' => $status->value,
            'overridden' => $overridden,
            'close_reason' => $closing ? $closeReason->value : null,
        ]);

        return [
            'job_id' => $job->id,
            'status' => $status->value,
            'version' => $job->version,
            'overridden' => $overridden,
        ];
    }

    /**
     * @return array{contact_id: string, added: bool, version: int}
     */
    public static function addContact(ActionContext $context, Job $job, Person $person, ?string $note): array
    {
        $existing = JobContact::query()
            ->where('job_id', $job->id)
            ->where('person_id', $person->id)
            ->first();

        if ($existing !== null) {
            return ['contact_id' => $existing->id, 'added' => false, 'version' => $job->version];
        }

        $note = trim((string) $note);
        $contact = $job->contacts()->create([
            'person_id' => $person->id,
            'note' => $note === '' ? null : $note,
        ]);
        AggregateVersion::advance($job, $job->version);
        $context->record(JobContactAdded::class, $job->id, ['person_id' => $person->id]);

        return ['contact_id' => $contact->id, 'added' => true, 'version' => $job->version];
    }

    /**
     * @return array{removed: bool, version: int}
     */
    public static function removeContact(ActionContext $context, Job $job, string $personId): array
    {
        $contact = JobContact::query()
            ->where('job_id', $job->id)
            ->where('person_id', $personId)
            ->first();

        if ($contact === null) {
            return ['removed' => false, 'version' => $job->version];
        }

        $contact->delete();
        AggregateVersion::advance($job, $job->version);
        $context->record(JobContactRemoved::class, $job->id, ['person_id' => $personId]);

        return ['removed' => true, 'version' => $job->version];
    }
}
