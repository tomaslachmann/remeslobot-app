<?php

namespace App\Domain\Proposals\Commands\Outcome;

use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Kdy zprávy přišly, slovy v časovém pásmu firmy: doplněk věty souhlasu ({@see ReportsOutcome}) tak řekne, které
 * zprávy zůstaly bez odpovědi, bez jejich textu (obsah zákazníka do věty nepatří). Sdílí ho příkazy, jejichž
 * provedení přesouvá zprávy (sloučení lidí, přiřazení místnosti).
 */
final class SpokenMessageTimes
{
    /**
     * Časy zpráv `$ids` od nejstarší, ve firmě z kontextu; zprávy, které tu nejsou, vynechá.
     *
     * @param  array<mixed>  $ids
     * @return list<string>
     */
    public static function of(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $timezone = Company::query()->findOrFail(CompanyContext::active())->timezone;

        return array_values(RoomMessage::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->pluck('created_at')
            ->map(fn (mixed $at): string => SpokenTime::of(CarbonImmutable::parse(is_string($at) || $at instanceof DateTimeInterface ? $at : null), $timezone))->all());
    }
}
