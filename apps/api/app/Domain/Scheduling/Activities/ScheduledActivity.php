<?php

namespace App\Domain\Scheduling\Activities;

use App\Domain\Scheduling\ActivityPlanner;
use App\Domain\Scheduling\SchedulingServiceProvider;
use App\Support\Registry\Named;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Pravidelná činnost (CONTEXT: Činnost): kdy má firma příští běh, dokdy se zmeškaný dožene a co běh udělá. Modul patří
 * doméně, která činnost dělá, a registruje se pod {@see SchedulingServiceProvider::ACTIVITIES}. Obě metody volá
 * {@see ActivityPlanner} ve firmě z kontextu, v téže transakci, ve které zapíše další termín.
 */
interface ScheduledActivity extends Named
{
    /**
     * Nejbližší nevyřízený běh podle dohod a kalendáře platných v `$now`; `null`, když firma činnost zapnutou nemá nebo
     * žádný běh nenajde. Čas v minulosti znamená, že je běh na řadě hned; zmeškaný, který už se nedohání, modul přeskočí.
     *
     * @param  LocalDate|null  $since  období před tímto dnem má firma vyřízená; `null` = plán ještě nemá. Modul, který
     *                                 vyřízené pozná z vlastních dat, ho nečte
     */
    public function next(CarbonImmutable $now, ?LocalDate $since): ?PlannedRun;

    /**
     * Udělá běh `$run`, který v téže transakci vrátila {@see self::next()}. Druhé volání za totéž období nic nezdvojí.
     *
     * @return bool `false`, když část práce zbyla: co se povedlo, zůstane, a období se zkusí znovu. Výjimka vrátí vše
     */
    public function run(PlannedRun $run): bool;
}
