<?php

namespace App\Domain\Jobs\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobContactRemoved;
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobCustomerChanged;
use App\Domain\Jobs\Events\JobRenamed;
use App\Domain\Jobs\Events\JobSiteSet;
use App\Domain\Jobs\Events\JobStatusChanged;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Jobs\JobSite;
use App\Domain\Jobs\JobsServiceProvider;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\Jobs\StatusFollowers\JobStatusFollower;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;

/**
 * Zápisy do agregátu zakázky, společné pro akce modulu. Každý zápis zaznamená svou událost
 * a posune verzi agregátu.
 */
final class JobRecords
{
    /**
     * Založí zakázku v počátečním stavu, o kterém už rozhodla {@see JobStatusPolicy::allowsInitial()}.
     * Uzavřená zakázka (import) chce důvod stejně jako přechod; událost je jediná `job.created`
     * se stavem v datech, žádné vymyšlené přechody.
     *
     * @throws Rejection
     */
    public static function create(
        ActionContext $context,
        Person $customer,
        string $title,
        ?JobSite $site,
        string $sourceChannel,
        JobStatus $status,
        ?CloseReason $closeReason,
        ?string $closeNote,
    ): Job {
        [$reason, $note] = self::closing($status, $closeReason, $closeNote);

        $job = Job::query()->create([
            'customer_person_id' => $customer->id,
            'title' => $title,
            'job_site_address' => $site?->address,
            'status' => $status,
            'status_overridden' => false,
            'close_reason' => $reason,
            'close_note' => $note,
            'source_channel' => $sourceChannel,
            'version' => 1,
        ]);

        $context->record(JobCreated::class, $job->id, [
            'customer_person_id' => $customer->id,
            'status' => $status->value,
            'source_channel' => $sourceChannel,
            'close_reason' => $reason?->value,
        ]);

        return $job;
    }

    /**
     * Zapíše nový stav. O povolení přechodu i o verzi rozhoduje volající
     * ({@see JobStatusPolicy}, `AggregateVersion::expect`); tady se hlídá důvod uzavření
     * a verze se posune pod zámkem řádku.
     *
     * @return array{job_id: string, status: string, version: int, overridden: bool}
     *
     * @throws Rejection
     */
    public static function transition(
        ActionContext $context,
        Job $job,
        JobStatus $status,
        bool $overridden,
        ?CloseReason $closeReason,
        ?string $closeNote,
    ): array {
        [$reason, $note] = self::closing($status, $closeReason, $closeNote);
        $previous = $job->status;
        // Uzavřenou zakázku vymazaného zákazníka (#296) už nic neotevře, ani odeslaná nabídka. Zámek zákazníka netřeba:
        // souběžný výmaz čeká na zámek zakázky a otevřenou pak uzavře.
        $policy = app(JobStatusPolicy::class);
        if ($policy->isTerminal($previous) && ! $policy->isTerminal($status)) {
            UnmergedPerson::refuseErased($job->customer()->firstOrFail());
        }

        $job->fill([
            'status' => $status,
            'status_overridden' => $overridden,
            'close_reason' => $reason,
            'close_note' => $note,
        ]);
        AggregateVersion::advance($job, $job->version);
        $job->save();

        $context->record(JobStatusChanged::class, $job->id, [
            'previous_status' => $previous->value,
            'status' => $status->value,
            'overridden' => $overridden,
            'close_reason' => $reason?->value,
        ]);
        self::notifyFollowers($context, $job);

        return [
            'job_id' => $job->id,
            'status' => $status->value,
            'version' => $job->version,
            'overridden' => $overridden,
        ];
    }

    /**
     * Zapíše místo realizace a nabídku `place_id` k němu. Co smí být ověřené a kterým místem,
     * rozhodl volající ({@see SetJobSite}); ověřené místo nabídku nedrží. V události je jen to,
     * jestli je místo ověřené (ADR 0040).
     *
     * @param  list<string>  $offeredPlaceIds
     * @return array{job_id: string, verified: bool, version: int}
     */
    public static function setSite(ActionContext $context, Job $job, JobSite $site, array $offeredPlaceIds): array
    {
        $job->fill([
            'job_site_address' => $site->address,
            'job_site_place_id' => $site->placeId,
            'job_site_offered_place_ids' => $site->verified() || $offeredPlaceIds === [] ? null : $offeredPlaceIds,
        ]);
        AggregateVersion::advance($job, $job->version);
        $job->save();

        $context->record(JobSiteSet::class, $job->id, ['verified' => $site->verified()]);

        return ['job_id' => $job->id, 'verified' => $site->verified(), 'version' => $job->version];
    }

    /**
     * Zákazník zakázky dostane roli zákazník, když ji ještě nemá (#260); ostatní role mu zůstanou. Volá se před
     * `UnmergedPerson::share`: zamkne člověka pro zápis dřív než sdílený zámek, ať se zámek v transakci nezesiluje.
     *
     * @throws Rejection
     */
    public static function ensureCustomerRole(ActionContext $context, string $personId): void
    {
        if (! RoleAssignment::query()->where('person_id', $personId)->where('role', PersonRole::Customer)->exists()) {
            (new AddPersonRole($personId, PersonRole::Customer))->handle($context);
        }
    }

    /**
     * Zapíše nový název; o jeho podobě a verzi rozhodl volající. V události není (ADR 0040).
     *
     * @return array{job_id: string, version: int}
     */
    public static function rename(ActionContext $context, Job $job, string $title, int $expectedVersion): array
    {
        $job->fill(['title' => $title]);
        AggregateVersion::advance($job, $expectedVersion);
        $job->save();
        $context->record(JobRenamed::class, $job->id, []);

        return ['job_id' => $job->id, 'version' => $job->version];
    }

    /**
     * Zapíše jiného zákazníka; o tom, že to jde, rozhodl volající. Místnost zákazníka zakázka nedrží
     * sloupcem ({@see JobCustomerRoom}), takže jde za novým zákazníkem sama.
     *
     * @return array{job_id: string, customer_person_id: string, version: int}
     */
    public static function changeCustomer(ActionContext $context, Job $job, Person $customer, int $expectedVersion): array
    {
        $previous = $job->customer_person_id;
        $job->fill(['customer_person_id' => $customer->id]);
        AggregateVersion::advance($job, $expectedVersion);
        $job->save();
        $context->record(JobCustomerChanged::class, $job->id, [
            'previous_customer_person_id' => $previous,
            'customer_person_id' => $customer->id,
        ]);

        return ['job_id' => $job->id, 'customer_person_id' => $customer->id, 'version' => $job->version];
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

    /**
     * Důvod a poznámka uzavření: ztracená a zrušená zakázka chce důvod, který k jejímu stavu
     * patří; ostatní stavy důvod ani poznámku nemají.
     *
     * @return array{0: ?CloseReason, 1: ?string}
     *
     * @throws Rejection
     */
    private static function closing(JobStatus $status, ?CloseReason $closeReason, ?string $closeNote): array
    {
        $policy = app(JobStatusPolicy::class);
        $note = trim((string) $closeNote);

        if (! $policy->requiresCloseReason($status)) {
            if ($closeReason !== null || $note !== '') {
                throw new Rejection('close_reason_not_allowed', 'Důvod uzavření patří jen ztracené nebo zrušené zakázce.');
            }

            return [null, null];
        }
        if ($closeReason === null) {
            throw new Rejection('close_reason_required', 'Ztracená nebo zrušená zakázka musí mít důvod.');
        }
        if (! $policy->allowsCloseReason($status, $closeReason)) {
            throw new Rejection('close_reason_not_allowed', 'Tenhle důvod k danému koncovému stavu nepatří.');
        }

        return [$closeReason, $note === '' ? null : $note];
    }

    /** Moduly, které stav zakázky promítnou do svých dat (#1534), v téže transakci a pod zámkem zakázky. */
    private static function notifyFollowers(ActionContext $context, Job $job): void
    {
        foreach (app()->tagged(JobsServiceProvider::STATUS_FOLLOWERS) as $follower) {
            if ($follower instanceof JobStatusFollower) {
                $follower->follow($context, $job);
            }
        }
    }
}
