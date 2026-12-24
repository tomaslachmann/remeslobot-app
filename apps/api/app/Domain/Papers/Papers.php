<?php

namespace App\Domain\Papers;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Documents\Customer\ErasedCustomerDocuments;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Čtení dokumentů firmy z aktivního kontextu pro ostatní moduly. Obsah je v {@see Paper::latestVersion()}, starší znění
 * ve {@see Paper::versions()}.
 */
final class Papers
{
    /** Druh záznamu šuplíku, pod kterým jde dokument číst; adresa je `papers/{id}`. */
    public const string RECORD_KIND = 'papers';

    /**
     * Dokument podle ID, i zahozený (stav říká řádek).
     *
     * @throws ModelNotFoundException cizí nebo neexistující dokument (404)
     */
    public static function find(string $paperId): Paper
    {
        return AggregateLookup::find(Paper::class, $paperId);
    }

    /**
     * Nezahozené dokumenty zakázky od nejnovějšího; cizí nebo neexistující zakázka je 404.
     *
     * @return Collection<int, Paper>
     *
     * @throws ModelNotFoundException
     */
    public static function ofJob(string $jobId): Collection
    {
        return self::kept()->where('job_id', AggregateLookup::find(Job::class, $jobId)->id)->orderByDesc('id')->get();
    }

    /**
     * Nezahozené dokumenty člověka od nejnovějšího ({@see self::belongingTo()}).
     *
     * @return Collection<int, Paper>
     */
    public static function ofPerson(string $personId): Collection
    {
        return self::belongingTo(self::kept(), $personId)->orderByDesc('id')->get();
    }

    /**
     * Zúží dokumenty na ty, které patří člověku: přímo jeho i u zakázek, kde je zákazníkem. ID sloučeného vede na
     * výsledného.
     *
     * @param  Builder<Paper>  $papers
     * @return Builder<Paper>
     */
    public static function belongingTo(Builder $papers, string $personId): Builder
    {
        $current = PersonMerge::currentId($personId);

        return $papers->where(fn (Builder $owned) => $owned->where('person_id', $current)
            ->orWhereIn('job_id', Job::query()->where('customer_person_id', $current)->select('id')));
    }

    /** @return Builder<Paper> nezahozené dokumenty bez řazení */
    public static function kept(): Builder
    {
        return Paper::query()->whereNull('discarded_at');
    }

    /** @return Builder<Paper> nezahozené dokumenty, se kterými Bára smí pracovat ({@see self::withoutErased()}) */
    public static function offered(): Builder
    {
        return self::withoutErased(self::kept());
    }

    /**
     * `$papers` bez dokumentů vymazaných zákazníků (#297, ADR 0040); jediná definice toho pojmu, vzor
     * {@see ErasedCustomerDocuments}. Dokument vymazaného patří člověku s `erased_at` nebo jeho zakázce, anebo je pro něj
     * psaná poslední verze a zakázka mezitím přešla na jiného zákazníka. Zůstávají jen podepsané, ostatní výmaz smazal.
     *
     * @param  Builder<Paper>  $papers
     * @return Builder<Paper>
     */
    public static function withoutErased(Builder $papers): Builder
    {
        $erased = Person::query()->whereNotNull('erased_at');
        // ID zákazníka je ve snímku verze text, ne uuid.
        $written = PaperVersion::query()->whereIn('parties->customer->person_id', $erased->clone()->selectRaw('id::text'))
            ->whereNotExists(fn (QueryBuilder $newer) => $newer->from('paper_versions as newer')
                ->whereColumn('newer.paper_id', 'paper_versions.paper_id')->whereColumn('newer.number', '>', 'paper_versions.number'));

        return $papers->whereNotIn('id', Paper::query()
            ->whereIn('job_id', JobCustomer::jobsOfErased()->select('id'))
            ->orWhereIn('person_id', $erased->select('id'))
            ->orWhereIn('id', $written->select('paper_id'))
            ->select('id'));
    }
}
