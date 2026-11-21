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
use App\Domain\Appointments\Travel\TravelCoverage;
use App\Domain\Appointments\Travel\WindowLegs;
use App\Domain\Appointments\Travel\WindowTravel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\FollowUpAppointments;
use App\Domain\Assistant\Tools\CheckEvidence;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\InputDays;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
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
 * Okna jsou zkrácená o cestu od termínu, který má řemeslník ten den před oknem, a k termínu po něm
 * ({@see WindowTravel}, #143). Jede se na místo realizace zákazníka, když má jedinou otevřenou zakázku
 * s ověřenou adresou; jinak kód cíl nehádá. Co se o cestě zjistit nepodařilo, říká `travel`, aby se
 * Bára mohla zeptat. Kalendář se čte v transakci firmy, geocoding a trasy až po ní.
 *
 * Úspěšné volání je podklad kontroly `calendar_checked` (#1208): Bára se podívala do kalendáře, a do kterých dnů (#1179).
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

    /** Co okna vědí o cestě, podle {@see TravelCoverage}. Věta je pro Báru, ne pro zákazníka. */
    public const array TRAVEL = [
        'counted' => 'Okna už počítají s cestou od zakázky, kterou má řemeslník ten den před oknem, a k zakázce po něm. Je to čas jízdy bez provozu.',
        'no_destination' => 'Okna s cestou od ostatních zakázek toho dne nepočítají: zákazník nemá u jedné otevřené zakázky adresu ověřenou na mapě.',
        'incomplete' => 'U některých oken se cestu od sousední zakázky toho dne zjistit nepodařilo, ta jsou jen podle kalendáře.',
    ];

    private const string DESCRIPTION = 'Podíváš se řemeslníkovi do kalendáře, kdy má ve dnech od–do volno (nejvýš 31 dní a nejvýš rok dopředu). Vezmi období, na které se zákazník ptá; když žádné neřekne, dnešek a šest dalších dní. '
        .'Okna (windows) začínají až od earliest_start: dřívější čas řemeslník nestihne potvrdit, ten s ním domluví sám. minutes říká, jak dlouhý čas v okně vybrat; null znamená, že délku určí práce. Okno je volno, ne domluvený termín.';

    public function __construct(private AppointmentKinds $kinds, private FollowUpAppointments $followUps) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $kind = json_encode(['type' => 'string', 'enum' => $this->kinds->names(), 'description' => 'Druh termínu, na který se zákazník ptá.'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{"kind":'.$kind.',"from":'.InputDays::DATE_SCHEMA.',"to":'.InputDays::DATE_SCHEMA.'},"required":["kind","from","to"]}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Které dny Bára v kalendáři viděla (#1179): rozsahy `from`–`to` úspěšných volání, jak je kód ověřil. */
    public function checkEvidence(array $calls): ?array
    {
        $ranges = array_filter(array_map(fn (ToolCall $call) => InputDays::range($call), $calls), fn (InputDays|string $range) => $range instanceof InputDays);
        $days = array_values(array_map(fn (InputDays $range) => ['from' => (string) $range->from, 'to' => (string) $range->to], $ranges));

        return $days === [] ? null : ['kind' => ClaimCheck::CALENDAR_CHECKED, 'content' => ['tool' => self::NAME, 'days' => $days]];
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
        $input = InputDays::range($call);
        if (is_string($input)) {
            return ToolOutcome::error($input);
        }

        $read = CompanyContext::run($run->turn->companyId, fn () => $this->read($run, $kind, $input));
        if ($read instanceof ToolOutcome) {
            return $read;
        }
        [$company, $worker, $free, $destination, $legs] = $read;
        // Síť, proto až po transakci.
        $travelled = app(WindowTravel::class)->shorten($company->id, $free, $destination, $legs);
        $free = $travelled->free;
        $timezone = $company->timezone;

        return SourcedResult::of(self::NAME, [
            'from' => (string) $input->from,
            'to' => (string) $input->to,
            'earliest_start' => IsoTimeRange::instantIn($free->earliest, $timezone),
            'minutes' => $free->minutes,
            'travel' => self::TRAVEL[$travelled->coverage->value],
            'windows' => array_map(fn (TimeRange $window) => ['id' => new FreeWindow($company->id, $worker, $kind, $window, $free->minutes)->id, ...IsoTimeRange::toFieldsIn($window, $timezone)], $free->windows),
        ]);
    }

    /**
     * Čte ve firmě tahu. Místnost bez člověka nic nepodrží, proto ani kalendář nedostane (jako scénář firmy).
     * Vrací chybu pro model, nebo firmu, řemeslníka, okna, ověřené místo zákazníka a sousední termíny oken.
     *
     * @return ToolOutcome|array{Company, string, OfferableWindows, string|null, list<WindowLegs>}
     */
    private function read(ToolRun $run, AppointmentKind $kind, InputDays $input): ToolOutcome|array
    {
        $customer = RoomCustomer::of($run->turn->subjectId);
        if ($customer === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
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

        return [$company, $worker, $free, self::destination($customer), app(DayNeighbours::class)->of($worker, $free->windows, $timezone, $except)];
    }

    /**
     * Ověřené místo, kam by řemeslník k zákazníkovi jel: místo realizace jeho jediné otevřené zakázky.
     * Bez zakázky, s víc zakázkami nebo bez ověřené adresy `null`; kód mezi zakázkami nevybírá.
     */
    private static function destination(string $customerId): ?string
    {
        $jobs = app(CustomerJobs::class);
        $open = $jobs->open($customerId);

        return count($open) === 1 ? $jobs->ofPerson($customerId, $open[0]['id'])?->site()?->placeId : null;
    }
}
