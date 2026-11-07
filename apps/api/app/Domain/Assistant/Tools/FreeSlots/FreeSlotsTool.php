<?php

namespace App\Domain\Assistant\Tools\FreeSlots;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanCalendar;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\LocalDate;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj subjektu `free_slots(kind, from, to)` (#435; zakladatel: „Samostatný ticket
 * (Doporučeno)“, „Jen customer a phone (Doporučeno)“): Bára se podívá do kalendáře řemeslníka, kdy
 * má volno v období, na které se zákazník ptá ({@see AlternativeSlots::windows()}). Dává jí jen
 * kalendář do ruky; kdy čas nabídne nebo podrží, posoudí podle kontextu (#444).
 *
 * Výsledek jsou jen okna volna, jejich délka a odkud nabízet jde: žádný termín, zakázka, člověk ani
 * důvod, proč je jinde obsazeno. Čas je v pásmu firmy. Na rozdíl od `free_time` (řemeslníkovi) neví-li
 * kalendář všechno, neřekne nic: neznámé není volné. Řemeslník je {@see TurnWorker}, zákazník
 * z místnosti tahu; nic z toho není argument modelu. Čte pod RLS firmy tahu. Třída rizika je čtení.
 *
 * TODO(#444): tah zákazníka nezná dnešek ani den v týdnu (jen `received_at` v UTC) a okna den v týdnu
 * nenesou, takže Bára může na „příští středu dopoledne?“ vydat čtvrteční okno za středu. V režimu
 * řemeslníka je `today` a `weekday` v kontextu, v místnosti ne. Neověřeno se skutečným modelem.
 */
final readonly class FreeSlotsTool implements Free, TurnTool
{
    public const string NAME = 'free_slots';

    /** Na kolik dní nejvýš Bára volno hledá (moje volba, implementace; stejně jako `free_time`). */
    public const int MAX_DAYS = 31;

    /** Na kolik let dopředu od dneška firmy Bára volno hledá (moje rozhodnutí, manažer). */
    public const int MAX_YEARS_AHEAD = 1;

    public const string NO_CUSTOMER = 'Nevíš, s kým mluvíš, a podržet mu termín nejde. Žádný čas mu neříkej; termín domluví řemeslník.';

    public const string NO_WORKER = 'Ve firmě je víc lidí a není jasné, kdo by k zákazníkovi jel, takže nevíš, čí volno říct. Žádný čas neříkej; termín domluví řemeslník.';

    public const string CALENDAR_UNKNOWN = 'Kalendář řemeslníka teď celý nevidíš, takže nevíš, kdy má volno. Žádný čas zákazníkovi neříkej; termín domluví řemeslník.';

    public const string TOO_FAR = 'Tak daleko řemeslník kalendář nemá. Žádný čas neříkej; termín domluví řemeslník.';

    public const string INVALID_RANGE = 'Volno hledáš ve dnech od–do, nejvýš '.self::MAX_DAYS.' dní. Zkus kratší období.';

    private const string DESCRIPTION = 'Podíváš se řemeslníkovi do kalendáře, kdy má ve dnech od–do volno (nejvýš 31 dní a nejvýš rok dopředu). Vezmi období, na které se zákazník ptá; když žádné neřekne, dnešek a šest dalších dní. '
        .'Okna (windows) začínají až od earliest_start: dřívější čas řemeslník nestihne potvrdit, ten s ním domluví sám. minutes říká, jak dlouhý čas v okně vybrat; null znamená, že délku určí práce. Okno je volno, ne domluvený termín.';

    public function __construct(private AppointmentKinds $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kind = json_encode(['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu, na který se zákazník ptá.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"kind":'.$kind.',"from":'.TradesmanCalendar::DATE_SCHEMA.',"to":'.TradesmanCalendar::DATE_SCHEMA.'},"required":["kind","from","to"]}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Phone];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $kind = AppointmentKind::tryFrom(is_string($call->input['kind'] ?? null) ? $call->input['kind'] : '');
        if ($kind === null) {
            return ToolOutcome::error('Takový druh termínu neznáš. Pošli jeden z: '.implode(', ', $this->kinds->names()).'.');
        }
        $from = TradesmanCalendar::date($call, 'from');
        $to = TradesmanCalendar::date($call, 'to');
        if ($from === null || $to === null) {
            return ToolOutcome::error(TradesmanCalendar::INVALID_DATE);
        }
        if ($to->compare($from) < 0 || ($to->utcMidnight() - $from->utcMidnight()) / 86400 >= self::MAX_DAYS) {
            return ToolOutcome::error(self::INVALID_RANGE);
        }

        return CompanyContext::run($run->turn->companyId, fn () => $this->read($run, $kind, $from, $to));
    }

    /** Čte ve firmě tahu. Místnost bez člověka nic nepodrží, proto ani kalendář nedostane (jako scénář firmy). */
    private function read(ToolRun $run, AppointmentKind $kind, LocalDate $from, LocalDate $to): ToolOutcome
    {
        if (RoomCustomer::of($run->turn->subjectId) === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        $worker = TurnWorker::userId();
        if ($worker === null) {
            return ToolOutcome::error(self::NO_WORKER);
        }
        $timezone = Company::current()->timezone;
        $now = CarbonImmutable::now();
        if ($to->compare($timezone->localDate($now->setTimezone($timezone->name)->addYears(self::MAX_YEARS_AHEAD))) > 0) {
            return ToolOutcome::error(self::TOO_FAR);
        }
        $free = app(AlternativeSlots::class)->windows($worker, $kind, $timezone->days($from, $to), $now);
        if ($free === null) {
            return ToolOutcome::error(self::CALENDAR_UNKNOWN);
        }

        return SourcedResult::of(self::NAME, [
            'from' => (string) $from,
            'to' => (string) $to,
            'earliest_start' => $free->earliest->setTimezone($timezone->name)->format(DATE_ATOM),
            'minutes' => $free->minutes,
            'windows' => array_map(fn (TimeRange $window) => IsoTimeRange::toFieldsIn($window, $timezone), $free->windows),
        ]);
    }
}
