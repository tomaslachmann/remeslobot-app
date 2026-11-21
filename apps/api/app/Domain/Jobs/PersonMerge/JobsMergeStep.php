<?php

namespace App\Domain\Jobs\PersonMerge;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;

/**
 * Krok sloučení lidí pro zakázky (#1111): zakázky sloučeného člověka dostanou výsledného zákazníka
 * a jeho kontakty zakázek přejdou na výsledného, bez duplicit (unikát zakázka + člověk). Zákazník
 * nemůže být kontaktní osobou vlastní zakázky (`AddJobContact`), takže kontakt na zakázce, jejímž
 * zákazníkem je teď výsledný člověk, zmizí. Když jsou kontaktem oba, zůstane kontakt výsledného
 * i s poznámkou. Zakázka, které se změnil zákazník, posune verzi.
 */
final readonly class JobsMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'jobs';
    }

    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        Job::query()->where('customer_person_id', $from->id)
            ->update(['customer_person_id' => $into->id, 'version' => DB::raw('version + 1')]);

        $ownJobs = Job::query()->select('id')->where('customer_person_id', $into->id);
        JobContact::query()->whereIn('person_id', [$from->id, $into->id])->whereIn('job_id', $ownJobs)->delete();
        JobContact::query()->where('person_id', $from->id)
            ->whereIn('job_id', JobContact::query()->select('job_id')->where('person_id', $into->id))->delete();
        JobContact::query()->where('person_id', $from->id)->update(['person_id' => $into->id]);
    }
}
