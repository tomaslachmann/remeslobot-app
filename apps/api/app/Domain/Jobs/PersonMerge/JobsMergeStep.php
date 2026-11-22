<?php

namespace App\Domain\Jobs\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Events\JobContactAdded;
use App\Domain\Jobs\Events\JobContactRemoved;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro zakázky (#1111): zakázky sloučeného člověka dostanou výsledného zákazníka
 * a jeho kontakty zakázek přejdou na výsledného, bez duplicit (unikát zakázka + člověk). Zákazník
 * nemůže být kontaktní osobou vlastní zakázky (`AddJobContact`), takže kontakt na zakázce, jejímž
 * zákazníkem je teď výsledný člověk, zmizí. Když jsou kontaktem oba, zůstane kontakt výsledného;
 * poznámku sloučeného převezme, jen když vlastní nemá. Kontakty se mění jako v `JobRecords`:
 * odpojený má `job.contact_removed`, přepsaný odpojení sloučeného a připojení výsledného. Každá
 * dotčená zakázka posune verzi jednou.
 */
final readonly class JobsMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'jobs';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        /** @var list<string> $customerJobs */
        $customerJobs = Job::query()->where('customer_person_id', $from->id)->pluck('id')->all();
        Job::query()->whereIn('id', $customerJobs)->update(['customer_person_id' => $into->id]);

        $touched = $this->moveContacts($context, $from, $into);

        Job::query()->whereIn('id', array_unique([...$customerJobs, ...$touched]))
            ->update(['version' => DB::raw('version + 1')]);
    }

    /** @return list<string> zakázky, kterým se změnily kontakty */
    private function moveContacts(ActionContext $context, Person $from, Person $into): array
    {
        $contacts = JobContact::query()->whereIn('person_id', [$from->id, $into->id])->orderBy('job_id')->get()->groupBy('job_id');
        $ownJobs = Job::query()->whereIn('id', $contacts->keys())->where('customer_person_id', $into->id)->pluck('id')->flip();
        $touched = [];

        foreach ($contacts as $jobId => $rows) {
            $fromContact = $rows->firstWhere('person_id', $from->id);
            $intoContact = $rows->firstWhere('person_id', $into->id);
            $jobId = (string) $jobId;

            if ($ownJobs->has($jobId)) {
                $rows->each(fn (JobContact $contact) => $this->remove($context, $contact));
            } elseif ($fromContact !== null && $intoContact !== null) {
                $intoContact->note ??= $fromContact->note;
                $intoContact->save();
                $this->remove($context, $fromContact);
            } elseif ($fromContact !== null) {
                $fromContact->update(['person_id' => $into->id]);
                $context->record(JobContactRemoved::class, $jobId, ['person_id' => $from->id]);
                $context->record(JobContactAdded::class, $jobId, ['person_id' => $into->id]);
            } else {
                continue;
            }
            $touched[] = $jobId;
        }

        return $touched;
    }

    private function remove(ActionContext $context, JobContact $contact): void
    {
        $contact->delete();
        $context->record(JobContactRemoved::class, $contact->job_id, ['person_id' => $contact->person_id]);
    }
}
