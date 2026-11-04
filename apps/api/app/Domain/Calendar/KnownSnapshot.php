<?php

namespace App\Domain\Calendar;

/**
 * Snímek člena z toho, co kalendář zná, pro řemeslníka samotného (#219, rozhodnutí manažera
 * k PR #460): soukromé zdroje, které ještě nejsou napojené, v něm nejsou prázdné, ale neznámé
 * (`$unknown`, jména zdrojů). Čas nabízený zákazníkovi se z něj nepočítá: to je jen úplný
 * {@see CompanyCalendar::snapshot()}.
 */
final readonly class KnownSnapshot
{
    /**
     * @param  list<string>  $unknown  jména nenapojených zdrojů (`busy_time`, `absence`)
     */
    public function __construct(
        public CalendarSnapshot $snapshot,
        public array $unknown,
    ) {}
}
