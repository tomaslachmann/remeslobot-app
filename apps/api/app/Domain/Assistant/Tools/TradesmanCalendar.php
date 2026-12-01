<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\Tools\ListCalendarEntries\ListCalendarEntriesTool;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\Principal;
use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Closure;
use LogicException;

/**
 * Společné čtení kalendáře pro nástroje rozhovoru s řemeslníkem (#219) a myšlení (#1171): čí kalendář
 * ({@see self::member()}) a části termínů ve dnech od–do jako blok. Jediné místo, kde se kalendář
 * řemeslníka čte pro model, aby den, týden i měsíc vypadaly stejně. Dny ze vstupu: {@see InputDays}.
 *
 * TODO(#746): eval případ Hlídače, který se před rozhodnutím podívá do kalendáře (evaly se teď nespouštějí).
 */
final class TradesmanCalendar
{
    /** Chyba pro model, když firma tahu nemá zastupovaného člena (bez vlastníka), takže čí kalendář číst, není. */
    public const string NO_MEMBER = 'Firma teď nemá aktivního vlastníka, kalendář nepřečtu.';

    /**
     * Člen, jehož kalendář se čte, nikdy argument modelu: zastupovaný člen ({@see Principal::memberId()}).
     * V rozhovoru s řemeslníkem je to uživatel, za kterého parťák jedná (vlastník rozhovoru ověřený režimem);
     * když za žádného člena nejedná (Hlídač, `WatcherMode::actor()`), nejstarší vlastník firmy tahu (zakladatel
     * 18. 11. 2026 k #1171: „Toho, kdo má zakázku“, stejné pravidlo jako #1061). Firma tahu je vždy firma
     * běhu, takže kalendář jiné firmy se nepřečte. `null`, když firma vlastníka nemá.
     *
     * TODO(#192): až bude mít myšlení vlastního aktéra, předá ho jako jednajícího.
     */
    public static function member(ToolRun $run): ?string
    {
        $companyId = $run->turn->companyId;

        return CompanyContext::run($companyId, fn () => Principal::memberId($companyId, $run->actor()->id));
    }

    /**
     * Uživatel, za kterého parťák jedná, pro nástroje jen z rozhovoru s řemeslníkem. Bez jednajícího výjimka, ne
     * vlastník: nástroj pro režim bez aktéra je vědomé rozhodnutí a jde přes {@see self::member()}.
     */
    public static function worker(ToolRun $run): string
    {
        return $run->actor()->id ?? throw new LogicException('Kalendář řemeslníka čte jen parťák, který jedná za uživatele.');
    }

    /** Krátce do popisu nástrojů rozvrhu: co rozvrh nenese (společné pro den, týden i měsíc). */
    public const string NOT_IN_SCHEDULE = 'Obsazení a nepřítomnosti řemeslníka v rozvrhu nejsou.';

    /**
     * Věta pro výsledek rozvrhu: obsazení a nepřítomnosti v něm nejsou a kde se čtou (#1666). Čtecí nástroj jmenuje jen
     * tehdy, když ho tah má k dispozici (myšlení ho nemá), takže model nedostane odkaz na nástroj, který nezná.
     */
    private static function notInScheduleNote(ToolRun $run): string
    {
        $reads = array_filter(app(TurnTools::class)->forMode($run->turn->mode), fn (TurnTool $tool) => $tool->name() === ListCalendarEntriesTool::NAME) !== [];

        return self::NOT_IN_SCHEDULE.($reads ? ' Čtou se přes '.ListCalendarEntriesTool::NAME.' pro tytéž dny; co v kalendáři je, neříkej jen z rozvrhu ani ze staršího výpisu.' : '');
    }

    /**
     * Věta pro výsledek zápisu záznamu kalendáře (`record_busy_time`, `record_absence`): id zapsaného záznamu, aby
     * „zruš to“ v další zprávě nepotřebovalo nový výpis (#1666). Prázdná, když akce id nevrátila.
     */
    public static function entryIdSentence(mixed $entryId): string
    {
        return is_string($entryId) ? ' Id záznamu pro případné zrušení (entry_id): '.$entryId.'.' : '';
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
     * @param  (Closure(string, Timezone): array<string, mixed>)|null  $blockOnly  sloty, které má jen blok a model je nedostane, z člena a pásma
     */
    public static function schedule(ToolRun $run, string $source, string $blockType, LocalDate $from, LocalDate $to, array $slots, ?Closure $blockOnly = null): ToolOutcome
    {
        $member = self::member($run);
        if ($member === null) {
            return ToolOutcome::error(self::NO_MEMBER);
        }
        $timezone = self::timezone($run);
        $parts = CompanyContext::run($run->turn->companyId, fn () => app(WorkerSchedule::class)->between($member, $timezone->days($from, $to), $timezone));

        return SourcedResult::of($source, [...$slots, 'appointments' => ScheduleSlots::forModel($parts), 'note' => self::notInScheduleNote($run)], new Block($blockType, [...$slots, 'appointments' => ScheduleSlots::forBlock($parts), ...($blockOnly === null ? [] : $blockOnly($member, $timezone))]));
    }
}
