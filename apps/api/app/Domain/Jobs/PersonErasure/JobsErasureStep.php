<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro zakázky (#296, ADR 0040). Zakázkám, jejichž je zákazníkem, zmizí adresa místa realizace
 * s místy z geocodingu, poznámka k uzavření, obě strany zápisu poptávky a poznámky u kontaktních osob (jmenují vztah
 * k němu); název nahradí {@see Job::ERASED_TITLE}. Otevřená zakázka se uzavře (zakladatel 22. 12. 2026: „Říct předem
 * a uzavřít (Doporučeno)“): před domluvou jako ztracená, po ní jako zrušená, s důvodem {@see CloseReason::Other}. Uzavřená
 * zakázka svůj stav i důvod nemění a doklady zůstanou.
 * Kde je člověk jen kontaktní osobou, zmizí poznámka k němu a zakázka se jinak nemění, ani její verze: řádek zakázky by
 * krok zamykal proti pořadí v `ChangeJobCustomer` (zakázka, pak člověk).
 *
 * Tytéž texty zmizí i ze vstupů příkazů, které je zapsaly (#1570): pole, která příkaz sám označil ({@see PersonalInput}),
 * se nahradí `null`, i u odmítnutých pokusů; ID, stavy a výsledek zůstanou. Příkaz se k zakázce pozná podle `jobId`
 * ve vstupu, založení zakázky (i poptávka z rozhovoru) podle `job_id` ve výsledku a odmítnuté založení podle zákazníka ve vstupu. Poznámka ke
 * kontaktní osobě se rediguje i tam, kde je vymazaný jen kontaktní osobou.
 *
 * Zápis textu a adresy k zakázce drží zákazníka zamčeného ({@see JobCustomer::lockForText()}), takže se během výmazu
 * nevrátí. Zakázky se zamykají až po člověku, v pořadí podle ID.
 */
final readonly class JobsErasureStep implements ErasureStep
{
    /**
     * Příkazy, které nesou text zakázky a zakázku jmenují ve vstupu (`jobId`).
     *
     * @var list<class-string<PersonalInput>>
     */
    private const array JOB_COMMANDS = [
        AddJobContact::class, AdvanceJobStatus::class, KeepEnquiryBrief::class, OverrideJobStatus::class, RenameJob::class, SetJobSite::class,
    ];

    /**
     * Příkazy, které zakázku zakládají: ID zakázky mají až ve výsledku, ve vstupu zákazníka (`customerPersonId`).
     * Poptávka z rozhovoru ({@see OpenEnquiry}) volá založení přímo, takže má jen vlastní záznam.
     *
     * @var list<class-string<PersonalInput>>
     */
    private const array OPENING_COMMANDS = [CreateJob::class, OpenEnquiry::class];

    public function __construct(private JobStatusPolicy $policy) {}

    public function name(): string
    {
        return 'jobs';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $jobs = Job::query()->whereIn('customer_person_id', $personIds)->orderBy('id')->lock('for no key update')->get();
        foreach ($jobs as $job) {
            $job->fill([
                'title' => Job::ERASED_TITLE,
                'job_site_address' => null,
                'job_site_place_id' => null,
                'job_site_offered_place_ids' => null,
                'close_note' => null,
            ]);
            $closing = $this->policy->closingStatus($job->status);
            if ($closing !== null) {
                // Uloží i vyprázdněné texty: jedna změna, jedna verze.
                JobRecords::transition($context, $job, $closing, false, CloseReason::Other, null);

                continue;
            }
            AggregateVersion::advance($job, $job->version);
            $job->save();
        }
        EnquiryBrief::query()->whereIn('job_id', $jobs->modelKeys())->delete();
        JobContact::query()
            ->where(fn (Builder $contact) => $contact->whereIn('person_id', $personIds)->orWhereIn('job_id', $jobs->modelKeys()))
            ->whereNotNull('note')
            ->update(['note' => null]);

        /** @var list<string> $jobIds */
        $jobIds = $jobs->modelKeys();
        foreach (self::JOB_COMMANDS as $command) {
            InvocationInput::redact($context, $command, ['jobId' => $jobIds]);
        }
        foreach (self::OPENING_COMMANDS as $command) {
            InvocationInput::redact($context, $command, ['customerPersonId' => $personIds], ['job_id' => $jobIds]);
        }
        InvocationInput::redact($context, AddJobContact::class, ['personId' => $personIds]);
    }
}
