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
        string $sourceChannel,
    ): Job {
        $job = Job::query()->create([
            'customer_person_id' => $customer->id,
            'title' => $title,
            'job_site_address' => $site?->address,
            'status' => JobStatus::Enquiry,
            'status_overridden' => false,
            'close_reason' => null,
            'close_note' => null,
            'source_channel' => $sourceChannel,
            'version' => 1,
        ]);

        $context->record(JobCreated::class, $job->id, [
            'customer_person_id' => $customer->id,
            'status' => JobStatus::Enquiry->value,
            'source_channel' => $sourceChannel,
        ]);

        return $job;
    }

    /**
     * Zapíše nový stav. O povolení přechodu rozhoduje volající ({@see JobStatusPolicy}),
     * tady se hlídá koncový stav, důvod uzavření a verze agregátu.
     *
     * `$expectedVersion` posílá ruční přepis (ADR 0038: „zastaralé“); automatický přechod
     * ho neposílá, protože rozhoduje pod zámkem řádku podle aktuálního stavu.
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
        ?int $expectedVersion = null,
    ): array {
        $policy = new JobStatusPolicy;
        if ($policy->isTerminal($job->status)) {
            throw new Rejection('status_final', 'Uzavřená zakázka už nemění stav.');
        }

        $closing = $policy->requiresCloseReason($status);
        $reason = null;

        if ($closing) {
            if ($closeReason === null) {
                throw new Rejection('close_reason_required', 'Ztracená nebo zrušená zakázka musí mít důvod.');
            }
            if (! $policy->allowsCloseReason($status, $closeReason)) {
                throw new Rejection('close_reason_not_allowed', 'Tenhle důvod k danému koncovému stavu nepatří.');
            }
            $reason = $closeReason;
        } elseif ($closeReason !== null || trim((string) $closeNote) !== '') {
            throw new Rejection('close_reason_not_allowed', 'Důvod uzavření patří jen ztracené nebo zrušené zakázce.');
        }

        $previous = $job->status;
        $note = $closing ? trim((string) $closeNote) : '';

        $job->fill([
            'status' => $status,
            'status_overridden' => $overridden,
            'close_reason' => $reason,
            'close_note' => $note === '' ? null : $note,
        ]);
        AggregateVersion::advance($job, $expectedVersion ?? $job->version);
        $job->save();

        $context->record(JobStatusChanged::class, $job->id, [
            'previous_status' => $previous->value,
            'status' => $status->value,
            'overridden' => $overridden,
            'close_reason' => $reason?->value,
        ]);

        return [
            'job_id' => $job->id,
            'status' => $status->value,
            'version' => $job->version,
            'overridden' => $overridden,
        ];
    }

    /**
     * Přidání je množinové: existující kontakt se nezmění a nová poznámka se ignoruje.
     *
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
