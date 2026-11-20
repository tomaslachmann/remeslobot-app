<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects\Job;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubject;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Memories\MemorySubject;
use App\Domain\Memories\Recall\Touched;
use App\Domain\People\Person;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\RuleTarget;

/**
 * Zakázka (i bez vlastní místnosti): stav, zákazník a jeho místnost, ve které se o zakázce mluví
 * v její kapitole. Čekající návrhy jsou ty nad zakázkou ({@see JobSubject}, #1158): tam je zakládá myšlení
 * nad zakázkou (`JobTurnSubject`).
 */
final readonly class JobDossier implements DossierSubject
{
    public function __construct(private JobsUnderReview $reviews) {}

    public function name(): string
    {
        return CueSubject::JOB;
    }

    public function focus(string $subjectId): array
    {
        $job = AggregateLookup::find(Job::class, $subjectId);
        $customer = Person::query()->with('roles')->find($job->customer_person_id);
        $roles = $customer === null ? [] : array_values($customer->roles->map(fn (RoleAssignment $role) => $role->role)->all());

        return [
            'who' => [
                'job_details' => [
                    ...CustomerJobs::facts($job),
                    ...($this->reviews->among([$job->id]) === [] ? [] : ['under_review' => true]),
                    // Zápis poptávky (#1200): co je otevřené a na kom to stojí; Hlídač ho smí přepsat, když se něco uzavřelo.
                    ...(($brief = EnquiryBrief::ofJob($job->id)) === null ? [] : ['enquiry_brief' => $brief->forModel()]),
                ],
                'customer_name' => $customer?->display_name,
            ],
            'subject_ids' => [$job->id],
            'person_id' => $job->customer_person_id,
            'job_id' => $job->id,
            'room_id' => RoomCustomer::roomIdOfPerson($job->customer_person_id),
            'proposal_subject' => new SubjectRef(JobSubject::NAME, $job->id),
            'memory' => [new Touched(MemorySubject::Job, $job->id), new Touched(MemorySubject::Person, $job->customer_person_id)],
            'rule_target' => new RuleTarget($job->customer_person_id, $job->id, $roles),
        ];
    }
}
