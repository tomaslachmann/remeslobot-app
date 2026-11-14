<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Company\Company;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Dnešek a pásmo pro kontext tahu v pásmu firmy: rozhovor s řemeslníkem i místnost zákazníka (#444) ho
 * berou odsud, aby model „zítra“ nebo „příští středu“ přepočítal na data v obou stejně. Časy v kontextu
 * tahu (vstupy, historie místnosti, čekající otázky) mají posun tohoto pásma jako výsledky nástrojů
 * (#621, #663). Firmu čte z `CompanyContext` volajícího.
 */
final class TurnClock
{
    /** Teď v pásmu firmy. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::timezone()->name);
    }

    /** Pásmo firmy, ve kterém kontext tahu ukazuje modelu časy (#663). */
    public static function timezone(): Timezone
    {
        return Company::current()->timezone;
    }

    /**
     * Den okamžiku `$now` pro model: datum a den v týdnu česky.
     *
     * @return array{today: string, weekday: string}
     */
    public static function day(CarbonImmutable $now): array
    {
        return ['today' => $now->format('Y-m-d'), 'weekday' => self::weekday($now)];
    }

    /** Den v týdnu česky (pro model, aby „zítra“ a „ve čtvrtek“ přepočítal na data). */
    public static function weekday(CarbonImmutable $at): string
    {
        return SpokenTime::weekday($at);
    }
}
