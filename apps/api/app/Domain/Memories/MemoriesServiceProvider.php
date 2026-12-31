<?php

namespace App\Domain\Memories;

use App\Domain\Events\EventsServiceProvider;
use App\Domain\Memories\Events\MemoryForgotten;
use App\Domain\Memories\Events\MemoryRemembered;
use App\Domain\Memories\Learned\LearnedWeekActivity;
use App\Domain\Memories\Learned\LearnedWeekSummary;
use App\Domain\Memories\PersonErasure\MemoriesErasureStep;
use App\Domain\Memories\PersonMerge\MemoriesMergeStep;
use App\Domain\Memories\Recall\Subjects\Job\JobRecall;
use App\Domain\Memories\Recall\Subjects\None\UnboundRecall;
use App\Domain\Memories\Recall\Subjects\Person\PersonRecall;
use App\Domain\Memories\Recall\Subjects\RecallSubject;
use App\Domain\Memories\Recall\Subjects\RecallSubjects;
use App\Domain\Memories\Recall\Subjects\Tradesman\TradesmanRecall;
use App\Domain\Memories\Traces\MemoryTrace;
use App\Domain\Memories\Traces\MemoryTraces;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rules\RulesServiceProvider;
use App\Domain\Scheduling\SchedulingServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul paměti (CONTEXT: Paměť): zápis, oprava a zapomenutí (#284).
 *
 * Řemeslník ji Báře říká v rozhovoru nástrojem `remember` (#872); co řekl zákazník,
 * si zapamatuje, až když řemeslník u poznámky zvolí „Zapamatovat“ (#873).
 * Co má Bára v hlavě pořád, skládá `Recall\Recollections` (#901) a tah to nese v prefixu (#915);
 * co se jí vybaví, až přijde řeč na člověka nebo zakázku, skládá tamtéž (#932).
 * Co Bára ví o zákazníkovi, se kterým mluví, nese popis jeho místnosti (#903).
 * Zapomíná nástrojem `forget_memory` (#905).
 * Co se za týden naučila, připíše členům do rozhovoru `Learned\LearnedWeekActivity` (#286); dohodou jde vypnout (`Learned\LearnedWeekSummary`, #2540).
 */
final class MemoriesServiceProvider extends ServiceProvider
{
    /** Subjekty vybavování paměti ({@see RecallSubject}). */
    public const string RECALL_SUBJECTS = 'memories.recall_subjects';

    /** Stopy paměti podle původu ({@see MemoryTrace}). */
    public const string TRACES = 'memories.traces';

    public function register(): void
    {
        $this->app->tag([MemoriesMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([MemoriesErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        MemoryTraces::bind($this->app, self::TRACES);
        $this->app->tag([MemoryRemembered::class, MemoryForgotten::class], EventsServiceProvider::TYPES);
        $this->app->tag([TradesmanRecall::class, UnboundRecall::class, PersonRecall::class, JobRecall::class], self::RECALL_SUBJECTS);
        RecallSubjects::bind($this->app, self::RECALL_SUBJECTS);
        $this->app->tag([LearnedWeekActivity::class], SchedulingServiceProvider::ACTIVITIES);
        $this->app->tag([LearnedWeekSummary::class], RulesServiceProvider::ACTIVITIES);
    }
}
