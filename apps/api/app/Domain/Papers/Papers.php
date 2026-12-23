<?php

namespace App\Domain\Papers;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Jobs\Job;
use App\Domain\People\Merge\PersonMerge;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;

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
     * TODO(#2297): dokumenty sloučeného člověka převede na výsledného krok sloučení, do té doby se čtou i pod jeho ID.
     *
     * @param  Builder<Paper>  $papers
     * @return Builder<Paper>
     */
    public static function belongingTo(Builder $papers, string $personId): Builder
    {
        $current = PersonMerge::currentId($personId);
        $ids = [$current, ...PersonMerge::mergedInto($current)];

        return $papers->where(fn (Builder $owned) => $owned->whereIn('person_id', $ids)
            ->orWhereIn('job_id', Job::query()->whereIn('customer_person_id', $ids)->select('id')));
    }

    /** @return Builder<Paper> nezahozené dokumenty bez řazení */
    public static function kept(): Builder
    {
        return Paper::query()->whereNull('discarded_at');
    }
}
