<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Company\Company;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use LogicException;

/**
 * Společné čtení kalendáře pro nástroje rozhovoru s řemeslníkem (#219): čí kalendář (uživatel, za
 * kterého parťák jedná) a části termínů ve dnech od–do jako blok. Jediné místo, kde se kalendář
 * řemeslníka čte pro model, aby den, týden i měsíc vypadaly stejně. Dny ze vstupu: {@see InputDays}.
 */
final class TradesmanCalendar
{
    /**
     * Člen, jehož kalendář se čte: uživatel, za kterého parťák v tahu jedná (vlastník rozhovoru
     * ověřený režimem), nikdy argument modelu.
     */
    public static function worker(ToolRun $run): string
    {
        return $run->actor()->id ?? throw new LogicException('Kalendář řemeslníka čte jen parťák, který jedná za uživatele.');
    }

    /** Pásmo firmy tahu. */
    public static function timezone(ToolRun $run): Timezone
    {
        return CompanyContext::run($run->turn->companyId, fn () => Company::current()->timezone);
    }

    /**
     * Části termínů řemeslníka ve dnech `$from`–`$to` (včetně): model je dostane v obalu se
     * zdrojem, řemeslník jako blok `$blockType` se sloty `$slots` a `appointments`.
     *
     * @param  array<string, mixed>  $slots
     */
    public static function schedule(ToolRun $run, string $source, string $blockType, LocalDate $from, LocalDate $to, array $slots): ToolOutcome
    {
        $timezone = self::timezone($run);
        $parts = CompanyContext::run($run->turn->companyId, fn () => app(WorkerSchedule::class)->between(self::worker($run), $timezone->days($from, $to), $timezone));

        return SourcedResult::of($source, [...$slots, 'appointments' => ScheduleSlots::forModel($parts)], new Block($blockType, [...$slots, 'appointments' => ScheduleSlots::forBlock($parts)]));
    }
}
