<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Company\Company;
use Carbon\CarbonImmutable;

/**
 * Dnešek pro kontext tahu v pásmu firmy: rozhovor s řemeslníkem i místnost zákazníka (#444) ho
 * berou odsud, aby model „zítra“ nebo „příští středu“ přepočítal na data v obou stejně. Firmu čte
 * z `CompanyContext` volajícího.
 */
final class TurnClock
{
    /** Teď v pásmu firmy. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now(Company::current()->timezone->name);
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
        $czech = $at->locale('cs');

        return $czech instanceof CarbonImmutable ? $czech->dayName : '';
    }
}
