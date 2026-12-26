<?php

namespace App\Domain\Assistant\Tools\FreeSlots;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Booking\FreeWindow;
use App\Domain\Appointments\Booking\OfferableWindows;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Travel\DayNeighbours;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Appointments\Travel\TravelCoverage;
use App\Domain\Appointments\Travel\TravelledWindow;
use App\Domain\Appointments\Travel\WindowLegs;
use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\FollowUpAppointments;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\CheckEvidence;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\ToolTimes\ToolTimes;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Membership;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Čtecí nástroj subjektu `list_free_slots(kind, from, to)` (#435; zakladatel: „Samostatný ticket
 * (Doporučeno)“, „Jen customer a phone (Doporučeno)“): Bára se podívá do kalendáře řemeslníka, kdy
 * má volno v období, na které se zákazník ptá ({@see AlternativeSlots::windows()}). Dává jí jen
 * kalendář do ruky; kdy čas nabídne nebo podrží, posoudí podle kontextu (#444).
 *
 * Výsledek jsou jen okna volna, jejich délka a odkud nabízet jde: žádný termín, zakázka, člověk ani
 * důvod, proč je jinde obsazeno. Čas je v pásmu firmy. Každé okno má `id` ({@see FreeWindow}), podle
 * kterého ho Bára zákazníkovi řekne tvrzením `free_window` (#711). Na rozdíl od `get_free_time` (řemeslníkovi) neví-li
 * kalendář všechno, neřekne nic: neznámé není volné. Řemeslník je {@see TurnWorker}, zákazník
 * z místnosti tahu; nic z toho není argument modelu. Čte pod RLS firmy tahu. Třída rizika je čtení.
 *
 * Okna jsou zkrácená o dojezd od termínu, který má řemeslník ten den před oknem, a k termínu po něm
 * ({@see WindowTravel}, #143). Jede se na ověřené místo realizace zakázky zákazníka ({@see TravelDestination});
 * s víc otevřenými zakázkami ji model řekne volitelným `job_id`. U okna jsou minuty jízdy od sousedních
 * termínů, aby rezervu určila Bára (ADR 0046). Co okna o dojezdu vědí a co se zjistit nepodařilo, říká `travel`.
 * Kde okno ten den termín před sebou nebo po sobě nemá, počítá se cesta z výchozího místa řemeslníka a zpět;
 * co o ní okna vědí (i že výchozí místo není známo), říká `home_travel` ({@see HomeTravelFact}).
 * Kalendář se čte v transakci firmy, geocoding a trasy až po ní.
 *
 * TODO(#746): eval na výsledek s dojezdy (pole `travel` a `home_travel`, minuty u okna, `job_id`); evaly se teď nepouštějí.
 *
 * Úspěšné volání je podklad kontroly `calendar_checked` (#1208): Bára se podívala do kalendáře, a do kterých dnů (#1179);
 * dny období před nejdřívějším začátkem jsou místo toho v `too_late_to_verify` ({@see CalendarEvidence}, #714).
 */
final readonly class FreeSlotsTool implements CheckEvidence, Free, TurnTool
{
    public const string NAME = 'list_free_slots';

    /** Na kolik let dopředu od dneška firmy Bára volno hledá (moje rozhodnutí, manažer). */
    public const int MAX_YEARS_AHEAD = 1;

    public const string NO_CUSTOMER = 'Nevíš, s kým mluvíš, a podržet mu termín nejde. Žádný čas mu neříkej; termín domluví řemeslník.';

    public const string NO_WORKER = 'Ve firmě je víc lidí a není jasné, kdo by k zákazníkovi jel, takže nevíš, čí volno říct. Žádný čas neříkej; termín domluví řemeslník.';

    public const string CALENDAR_UNKNOWN = 'Kalendář řemeslníka teď celý nevidíš, takže nevíš, kdy má volno. Žádný čas zákazníkovi neříkej; termín domluví řemeslník.';

    public const string TOO_FAR = 'Tak daleko řemeslník kalendář nemá. Žádný čas neříkej; termín domluví řemeslník.';

    /** Proč není známo, kam by řemeslník jel, podle důvodu z {@see TravelDestination}. */
    private const array NO_DESTINATION = [
        TravelDestination::NO_JOB => 'zákazník nemá otevřenou zakázku.',
        TravelDestination::MANY_JOBS => 'zákazník má víc otevřených zakázek a není jasné, ke které se ptá. Pošli job_id té zakázky.',
        TravelDestination::NO_ADDRESS => 'zakázka zákazníka nemá adresu, kde se bude pracovat.',
        TravelDestination::UNVERIFIED_ADDRESS => 'adresu zakázky se nepodařilo ověřit na mapě.',
    ];

    /** Fakt k oknům zkráceným o cestu na minuty (zakladatel 22. 12. 2026: pracovní doba je včetně cesty). */
    public const string EVEN_TIMES = 'Okna jsou kvůli cestě na minuty přesně. Zákazníkovi neříkej celé okno ani čas typu 8:35, nabídni mu kulaté časy uvnitř okna, třeba 8:45 nebo 9:00.';

    private const string JOB_ID_SCHEMA = '{"type":["string","null"],"description":"Otevřená zakázka zákazníka, ke které se na termín ptá (z open_jobs v kontextu nebo z list_open_jobs). Nutné, jen když jich má víc: podle její adresy se počítá dojezd."}';

    private const string DESCRIPTION = 'Podíváš se řemeslníkovi do kalendáře, kdy má ve dnech od–do volno (nejvýš 31 dní a nejvýš rok dopředu). Vezmi období, na které se zákazník ptá; když žádné neřekne, dnešek a šest dalších dní. '
        .'Okna (windows) začínají až od earliest_start: dřívější čas se už nestihne ověřit, ten domluví řemeslník sám. Když období zasahuje před earliest_start, too_late říká, které jeho dny se už nestihnou ověřit; o volnu v nich nic nevíš. minutes říká, jak dlouhý čas v okně vybrat; null znamená, že délku určí práce. Okno je volno, ne domluvený termín.';

    public function __construct(private AppointmentKinds $kinds, private FollowUpAppointments $followUps, private TurnModes $modes) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kind = json_encode(['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu, na který se zákazník ptá.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"kind":'.$kind.',"from":'.InputDays::DATE_SCHEMA.',"to":'.InputDays::DATE_SCHEMA.',"job_id":'.self::JOB_ID_SCHEMA.'},"required":["kind","from","to"]}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Které dny Bára v kalendáři viděla a které se už nestihnou ověřit ({@see CalendarEvidence}). */
    public function checkEvidence(array $calls): array
    {
        return CalendarEvidence::of($calls);
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::of($call, $turn);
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
        $input = InputDays::range($call);
        if (is_string($input)) {
            return ToolOutcome::error($input);
        }

        $jobId = $call->input['job_id'] ?? null;
        $destination = TravelDestination::of($run, is_string($jobId) && trim($jobId) !== '' ? trim($jobId) : null);
        if (is_string($destination)) {
            return ToolOutcome::error($destination);
        }
        $read = CompanyContext::run($run->turn->companyId, fn () => $this->read($run, $kind, $input));
        if ($read instanceof ToolOutcome) {
            return $read;
        }
        [$company, $worker, $free, $legs, $home] = $read;
        // Síť, proto až po transakci.
        $travelled = app(WindowTravel::class)->shorten($company->id, $legs, $free->minutes, $destination->placeId, $home);
        $timezone = $company->timezone;
        $times = $this->modes->toolTimesOf($run->turn->mode);
        $tooLate = self::tooLate($input, $timezone->localDate($free->earliest), $times);

        return SourcedResult::of(self::NAME, [
            ...$times->day('from', $input->from),
            ...$times->day('to', $input->to),
            ...$times->dayStart('earliest_start', $free->earliest, $timezone),
            ...($tooLate === null ? [] : ['too_late' => $tooLate]),
            'minutes' => $free->minutes,
            'travel' => self::travel($travelled->coverage, $destination->reason),
            'home_travel' => HomeTravelFact::of($travelled->home),
            ...(self::uneven($travelled->windows) ? ['times_hint' => self::EVEN_TIMES] : []),
            'windows' => array_map(fn (TravelledWindow $window) => ['id' => new FreeWindow($company->id, $worker, $kind, $window->during, $free->minutes, WindowLegs::around($legs, $window->during)?->basis($destination->placeId, $home))->id, ...$times->window($window->during, $timezone), ...self::drive($window)], $travelled->windows),
        ]);
    }

    /**
     * Fakt od kódu o dnech období před nejdřívějším začátkem (`$earliest` je jeho den): ty se už nestihnou
     * ověřit a výsledek o volnu v nich nic neříká; `null`, když období před ním nezačíná.
     */
    private static function tooLate(InputDays $input, LocalDate $earliest, ToolTimes $times): ?string
    {
        ['late' => $late, 'seen' => $seen] = CalendarEvidence::split($input, $earliest);
        if ($late === null) {
            return null;
        }
        $whole = $seen === null;
        [$first, $last] = array_map($times->dayInText(...), $late);
        $sentence = $first === $last
            ? "Den {$first} se už nestihne ověřit: čas v něm nabídnout ani podržet nejde a o volnu v něm výsledek nic neříká."
            : "Dny {$first}–{$last} se už nestihnou ověřit: čas v nich nabídnout ani podržet nejde a o volnu v nich výsledek nic neříká.";

        return $sentence.($whole ? '' : ' Okna jsou jen ze dnů od earliest_start.');
    }

    /**
     * Co okna vědí o dojezdu. Věta je pro Báru, ne pro zákazníka, a neříká víc, než kód spočítal.
     *
     * @param  key-of<self::NO_DESTINATION>|null  $reason  proč není známo, kam by řemeslník jel
     */
    public static function travel(TravelCoverage $coverage, ?string $reason): string
    {
        $unknown = 'Kam by řemeslník k zákazníkovi jel, není známo: '.($reason === null ? 'cíl se nepodařilo určit.' : self::NO_DESTINATION[$reason]);

        return match ($coverage) {
            TravelCoverage::NoWindows => 'Ve dnech období od earliest_start nemá řemeslník žádné volné okno, takže dojezd nebylo k čemu počítat.'.($reason === null ? '' : " {$unknown}"),
            TravelCoverage::NoNeighbours => 'V těchto dnech nemá řemeslník před žádným oknem ani po něm jiný termín, takže okna dojezd od jiných termínů nezkracuje.'.($reason === null ? '' : " {$unknown}"),
            TravelCoverage::Counted => 'Okna už počítají s dojezdem od termínu, který má řemeslník ten den před oknem, a k termínu po něm. drive_from_previous_minutes je u okna počet minut jízdy bez provozu od toho předchozího termínu k zákazníkovi, drive_to_next_minutes od zákazníka k dalšímu termínu; okno začíná nejdřív po dojezdu a končí tak, aby řemeslník další termín stihl. Rezervu k tomu nikdo nepřidal.',
            TravelCoverage::Incomplete => 'Okna počítají s dojezdem od termínu před oknem a k termínu po něm jen tam, kde šel zjistit: kde je u okna drive_from_previous_minutes nebo drive_to_next_minutes null, dojezd neznáš a okno je na té straně jen podle kalendáře. Čísla jsou minuty jízdy bez provozu mezi sousedním termínem a zákazníkem, rezervu k nim nikdo nepřidal.',
            TravelCoverage::NoDestination => "Okna s dojezdem od ostatních termínů toho dne nepočítají. {$unknown}",
        };
    }

    /**
     * Začíná nebo končí některé okno zkrácené o cestu mimo celou čtvrthodinu?
     *
     * @param  list<TravelledWindow>  $windows
     */
    private static function uneven(array $windows): bool
    {
        return array_any($windows, fn (TravelledWindow $window): bool => array_filter($window->drive) !== []
            && ($window->during->start->getTimestamp() % 900 !== 0 || $window->during->end->getTimestamp() % 900 !== 0));
    }

    /** @return array<string, int|null> minuty dojezdu u okna pod jmény, která zná věta `travel` */
    private static function drive(TravelledWindow $window): array
    {
        $fields = [];
        foreach ($window->drive as $side => $minutes) {
            $fields["drive_{$side}_minutes"] = $minutes;
        }

        return $fields;
    }

    /**
     * Čte ve firmě tahu. Místnost bez člověka nic nepodrží, proto ani kalendář nedostane (jako scénář firmy).
     * Vrací chybu pro model, nebo firmu, řemeslníka, okna podle kalendáře, jejich sousední termíny a výchozí místo řemeslníka.
     *
     * @return ToolOutcome|array{Company, string, OfferableWindows, list<WindowLegs>, HomeBase|null}
     */
    private function read(ToolRun $run, AppointmentKind $kind, InputDays $input): ToolOutcome|array
    {
        $worker = TurnWorker::userId();
        if ($worker === null) {
            return ToolOutcome::error(self::NO_WORKER);
        }
        $company = Company::current();
        $timezone = $company->timezone;
        $now = CarbonImmutable::now();
        if ($input->to->compare($timezone->localDate($now->setTimezone($timezone->name)->addYears(self::MAX_YEARS_AHEAD))) > 0) {
            return ToolOutcome::error(self::TOO_FAR);
        }
        $except = $this->followUps->awaitingCustomer($run->turn);
        $free = app(AlternativeSlots::class)->windows($worker, $kind, $timezone->days($input->from, $input->to), $now, $except);
        if ($free === null) {
            return ToolOutcome::error(self::CALENDAR_UNKNOWN);
        }

        // Podržení, které se v tomhle tahu přesouvá, není soused, stejně jako u `suggest_other_time` ({@see ReachableTimes::fits()}).
        $own = [...DayNeighbours::ownOffers(RoomCustomer::of($run->turn->subjectId)), ...($this->followUps->movedHold($run->turn)?->ownTimeIds() ?? [])];

        return [$company, $worker, $free, app(DayNeighbours::class)->of($worker, $free->windows, $timezone, $own), Membership::activeFor($worker)?->homeBase()];
    }
}
