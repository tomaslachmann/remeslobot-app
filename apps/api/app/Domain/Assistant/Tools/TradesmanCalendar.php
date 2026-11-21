<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use LogicException;

/**
 * Společné čtení kalendáře pro nástroje rozhovoru s řemeslníkem (#219) a myšlení (#1171): čí kalendář
 * ({@see self::worker()}) a části termínů ve dnech od–do jako blok. Jediné místo, kde se kalendář
 * řemeslníka čte pro model, aby den, týden i měsíc vypadaly stejně. Dny ze vstupu: {@see InputDays}.
 *
 * TODO(#746): eval případ Hlídače, který se před rozhodnutím podívá do kalendáře (evaly se teď nespouštějí).
 */
final class TradesmanCalendar
{
    /**
     * Člen, jehož kalendář se čte, nikdy argument modelu: uživatel, za kterého parťák v tahu jedná
     * (vlastník rozhovoru ověřený režimem). Když za žádného člena nejedná (Hlídač, `WatcherMode::actor()`),
     * je to zastupovaný člen (CONTEXT: Zastupovaný člen; zakladatel 18. 11. 2026 k #1171: „Toho, kdo má
     * zakázku“, stejné pravidlo jako #1061), v pilotu vlastník firmy tahu ({@see Membership::eldestOwner()}).
     * Firma tahu je vždy firma běhu, takže kalendář jiné firmy se nepřečte.
     *
     * TODO(#596): člen termínu nebo zakázky, až bude přiřazení; když nikdo, dál vlastník.
     * TODO(#192): až bude mít myšlení vlastního aktéra, platí první větev.
     */
    public static function worker(ToolRun $run): string
    {
        $companyId = $run->turn->companyId;

        return $run->actor()->id
            ?? CompanyContext::run($companyId, fn () => Membership::eldestOwner($companyId))
            ?? throw new LogicException('Firma tahu nemá aktivního vlastníka, čí kalendář číst, nevím.');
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
