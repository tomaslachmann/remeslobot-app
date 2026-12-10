<?php

namespace App\Domain\Drawer\Records\Jobs;

use App\Domain\Drawer\Records\Documents\DocumentFilter;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Jobs\Job;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Zúžení záznamů, které vždy patří zakázce (nabídka), podle zákazníka a zakázky z filtrů dotazu. Doklady mohou být
 * i bez zakázky; ty zužuje {@see DocumentFilter}.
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
     * Jen záznamy zakázky z filtru dotazu, je-li v něm.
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
}
