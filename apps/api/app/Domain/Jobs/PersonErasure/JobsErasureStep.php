<?php

namespace App\Domain\Jobs\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobContact;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro zakázky (#296, ADR 0040). Zakázkám, jejichž je zákazníkem, zmizí adresa místa realizace
 * s místy z geocodingu, poznámka k uzavření, obě strany zápisu poptávky a poznámky u kontaktních osob (jmenují vztah
 * k němu); název nahradí {@see Job::ERASED_TITLE}. Zakázka, její stav, termíny a doklady zůstanou a jde ji dál vést.
 * Kde je člověk jen kontaktní osobou, zmizí poznámka k němu a zakázka se jinak nemění, ani její verze: řádek zakázky by
 * krok zamykal proti pořadí v `ChangeJobCustomer` (zakázka, pak člověk).
 *
 * Zápis textu a adresy k zakázce drží zákazníka zamčeného ({@see JobCustomer::lockForText()}), takže se během výmazu
 * nevrátí. Zakázky se zamykají až po člověku, v pořadí podle ID.
 */
final readonly class JobsErasureStep implements ErasureStep
{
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
            AggregateVersion::advance($job, $job->version);
            $job->save();
        }
        EnquiryBrief::query()->whereIn('job_id', $jobs->modelKeys())->delete();
        JobContact::query()
            ->where(fn (Builder $contact) => $contact->whereIn('person_id', $personIds)->orWhereIn('job_id', $jobs->modelKeys()))
            ->whereNotNull('note')
            ->update(['note' => null]);
    }
}
