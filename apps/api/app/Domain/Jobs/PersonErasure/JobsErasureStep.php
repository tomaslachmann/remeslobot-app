<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\PersonalInput;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventType;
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
use App\Domain\Jobs\Events\JobCreated;
use App\Domain\Jobs\Events\JobRenamed;
use App\Domain\Jobs\Events\JobSiteSet;
use App\Domain\Jobs\Internal\JobRecords;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Jobs\JobStatusPolicy;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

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
 * ve vstupu, založení zakázky podle `job_id` ve výsledku a odmítnuté založení podle zákazníka ve vstupu. Poznámka ke
 * kontaktní osobě se rediguje i tam, kde je vymazaný jen kontaktní osobou. U zakázky, která mezitím přešla na jiného
 * zákazníka, zmizí vstupy z doby, kdy byla vymazaného ({@see JobTenures}), a viditelné texty, které vznikly v té době
 * a nikdo je od té doby nepřepsal ({@see self::eraseWrittenFor()}); stav zakázky se nemění. Poznámku k uzavření z té doby
 * mít nemůže: uzavřenou zakázku přepsat nejde a znovuotevření poznámku smaže.
 *
 * Zápis textu a adresy k zakázce drží zákazníka zamčeného ({@see JobCustomer::lockForText()}), takže se během výmazu
 * nevrátí. Zakázky se zamykají až po člověku, v pořadí podle ID. Přepsané patří jinému zákazníkovi, kterého výmaz
 * nedrží, proto se zamykají předem ({@see LocksBeforeErasure}), dřív než jejich dohody a náklady: zápis nového zákazníka
 * drží zakázku a teprve pak její řádky. Souběžný převod zakázky zpátky na vymazávaného (`ChangeJobCustomer`: zakázka, pak
 * člověk) může skončit uváznutím jedné strany; data se tím neztratí.
 */
final readonly class JobsErasureStep implements ErasureStep, LocksBeforeErasure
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
     * Příkazy, které zakázku zakládají: její ID nesou až ve výsledku (`job_id`), ve vstupu jen zákazníka. Poptávka
     * z rozhovoru volá založení uvnitř své akce, takže má záznam jen pod svým typem.
     *
     * @var list<class-string<PersonalInput>>
     */
    private const array CREATING_COMMANDS = [CreateJob::class, OpenEnquiry::class];

    public function __construct(private JobStatusPolicy $policy, private JobTenures $tenures, private EventLog $events) {}

    public function name(): string
    {
        return 'jobs';
    }

    public function lock(ActionContext $context, array $personIds): void
    {
        $this->reassigned($personIds)->lock('for no key update')->get(['id']);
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
        $this->eraseWrittenFor($personIds);

        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            foreach (self::JOB_COMMANDS as $command) {
                InvocationInput::redact($context, $command, ['jobId' => $tenure->jobIds], during: $tenure->period);
            }
            foreach (self::CREATING_COMMANDS as $command) {
                InvocationInput::redact($context, $command, [], ['job_id' => $tenure->jobIds], during: $tenure->period);
            }
        }
        foreach (self::CREATING_COMMANDS as $command) {
            InvocationInput::redact($context, $command, ['customerPersonId' => $personIds]);
        }
        InvocationInput::redact($context, AddJobContact::class, ['personId' => $personIds]);
    }

    /**
     * Texty zakázek přepsaných na jiného zákazníka, které vznikly pro vymazaného a od té doby se nezměnily: název, adresa
     * (ověření místa její text nemění), obě strany zápisu poptávky a poznámky u kontaktních osob.
     *
     * @param  non-empty-list<string>  $personIds
     */
    private function eraseWrittenFor(array $personIds): void
    {
        $former = $this->tenures->formerOfPersons($personIds);
        // Zámek i tady: zakázka mohla na jiného zákazníka přejít až po {@see self::lock()}.
        $jobs = $this->reassigned($personIds)->lock('for no key update')->get()->keyBy('id');
        foreach ($former as $tenure) {
            foreach ($jobs->only($tenure->jobIds) as $job) {
                if ($this->wroteDuring($tenure->period, $job, JobRenamed::class)) {
                    $job->title = Job::ERASED_TITLE;
                }
                if ($this->wroteDuring($tenure->period, $job, JobSiteSet::class, ['verified' => 'false'])) {
                    $job->fill(['job_site_address' => null, 'job_site_place_id' => null, 'job_site_offered_place_ids' => null]);
                }
                if ($job->isDirty()) {
                    AggregateVersion::advance($job, $job->version);
                    $job->save();
                }
                foreach (EnquiryBrief::query()->where('job_id', $job->id)->get() as $brief) {
                    // Zápis se přepisuje celý: období řekne čas posledního přepsání (událost `job.brief_kept` text nenese).
                    // UUID nese milisekundy: o přepsání v téže milisekundě jako převod zakázky by rozhodla náhoda, ale zápis
                    // i převod drží zámek zakázky, takže k tomu prakticky nedojde.
                    if ($brief->updated_at !== null && $tenure->period->covers((string) Str::uuid7($brief->updated_at))) {
                        $brief->delete();
                    }
                }
            }
        }
        JobTenures::writtenDuring(JobContact::query(), $former)->whereNotNull('note')->update(['note' => null]);
    }

    /**
     * Vznikl dnešní text zakázky v `$period`? Naposled ho napsala poslední událost `$change`, a když žádná není, založení.
     *
     * @param  class-string<EventType>  $change
     * @param  array<string, string>  $payload
     */
    private function wroteDuring(InvocationPeriod $period, Job $job, string $change, array $payload = []): bool
    {
        $changes = $this->events->matching($change, $payload, $job->id);
        $written = end($changes) ?: $this->events->latest(JobCreated::class, $job->id);

        return $written !== null && $period->covers($written->id);
    }

    /**
     * Zakázky, které vymazávanému patřily a dnes mají jiného zákazníka.
     *
     * @param  non-empty-list<string>  $personIds
     * @return Builder<Job>
     */
    private function reassigned(array $personIds): Builder
    {
        $jobIds = array_merge([], ...array_map(fn (JobTenure $tenure): array => $tenure->jobIds, $this->tenures->formerOfPersons($personIds)));

        return Job::query()->whereKey($jobIds)->whereNotIn('customer_person_id', $personIds)->orderBy('id');
    }
}
