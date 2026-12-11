<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Drawer\Records\Documents\DocumentFilter;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Jobs\Job;
use App\Domain\People\PersonSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Zúžení záznamů, které patří zakázce (nabídka), podle zákazníka a zakázky z filtrů dotazu a podle jména zákazníka
 * z textu: jediné místo pro druhy, jejichž záznam nese `job_id`, ale ne zákazníka. Doklady mají vlastní
 * {@see DocumentFilter}, protože zákazník může být i bez zakázky.
 */
final class JobFilter
{
    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records  záznamy s `job_id`
     * @return Builder<TModel>
     */
    public static function apply(Builder $records, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            $records->whereIn('job_id', Job::query()->where('customer_person_id', $person)->select('id'));
        }

        return self::ofJob($records, $query);
    }

    /**
     * Záznamy zakázky z filtru `job` dotazu (bez filtru beze změny).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records  záznamy s `job_id`
     * @return Builder<TModel>
     */
    public static function ofJob(Builder $records, RecordQuery $query): Builder
    {
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $records->where('job_id', $job);
        }

        return $records;
    }

    /**
     * Záznamy zakázek, jejichž zákazník vyhovuje textu (jméno nebo krátké jméno).
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $records  záznamy s `job_id`
     * @return Builder<TModel>
     */
    public static function ofCustomerMatching(Builder $records, TextQuery $text): Builder
    {
        return $records->whereIn('job_id', Job::query()->whereHas('customer', fn (Builder $people) => $text->apply($people, PersonSearch::COLUMNS))->select('id'));
    }
}
