<?php

namespace App\Domain\Assistant\Tools\WithdrawHeldTime;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Result;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\WithdrawHeldTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Customer\EnquiryCard\TurnEnquiryCards;
use App\Domain\Assistant\Tools\CustomerAppointments;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Zákazník odvolá svůj podržený termín („tak už nic“) v rozhovoru `withdraw_held_time(starts_at)` (#1210, zakladatel
 * 18. 11. 2026: „Bára uvolní a řekne to (Recommended)“: „Termín sama uvolní, kartu stáhne a řemeslníkovi to řekne jednou
 * větou. Je to přání zákazníka o jeho vlastním termínu, nic neslibuje.“). Jestli zákazník odvolal, posoudí model
 * (ADR 0041, žádný slovník). Kód hlídá hranici: termín zákazníka místnosti tahu ({@see CustomerAppointments}), který čeká
 * na řemeslníka a začíná v `starts_at`; stáhne ho akce {@see WithdrawHeldTime} ve verzi, kterou nástroj ověřil, stejným
 * přechodem jako zákazník přes odkaz ({@see EndReason::Withdrawn}). Domluvený termín nezruší: ruší se podle dosavadních
 * pravidel, Bára ho předá řemeslníkovi. Zákazníka ani místnost argument neurčuje.
 *
 * Kartu termínu (otázku k podržení i srážku) stáhne konzument {@see StaleQuestions} z události uvolnění, stejně jako po
 * stažení přes odkaz. Řemeslník dostane jedinou větu {@see TurnNotice} nad termínem, se stejným textem jako po stažení
 * přes odkaz ({@see AppointmentReleased::noticeText()}): konzument změn od zákazníka změny od parťáka neoznamuje, takže
 * druhá nevznikne, a s povolením oblasti ji „proveď a oznam“ vezme pod týmž klíčem. Žádná otázka ani předání (#1181).
 * Poptávka bez termínu dostane na konci tahu zase kartu poptávky ({@see TurnEnquiryCards}): o poptávce, ne o termínu,
 * takže věta o termínu ji nezdvojuje.
 *
 * Obnovené volání vezme hotové stažení ({@see Actions::completed()}): kontrola před akcí by na uvolněný termín už
 * nenarazila. Jen režim zákazník (#707, `ToolModeSidesTest`); TODO(#1019) telefon.
 *
 * TODO(#746): eval sada neumí výchozí stav s termínem čekajícím na řemeslníka (`fixtures.appointments` zakládá jen
 * domluvené termíny); chybí případ „zákazník odvolá podržený termín“ i „zákazník jen váhá“.
 */
final readonly class WithdrawHeldTimeTool implements TurnTool
{
    public const string NAME = 'withdraw_held_time';

    /** Událost u řemeslníka pro kontrolu odpovědi (#745): žádost zákazníka se stáhla a řemeslník o tom dostal větu. */
    public const string REACHED = 'held_time_withdrawn';

    private const string DESCRIPTION = 'Zavolej, když zákazník jasně odvolal svůj termín, který čeká na potvrzení řemeslníka (třeba ho podržel a teď ho nechce). '
        .'Termín uvolníš, karta termínu se řemeslníkovi stáhne a řemeslník dostane zprávu. '
        .'Když zákazník jen váhá nebo odvolání není jasné, nevolej ho. Domluvený termín tím nezrušíš.';

    private const string STARTS_AT = 'Začátek čekajícího termínu, který zákazník odvolal, ISO 8601 s posunem, např. 2026-11-12T09:00:00+01:00.';

    public const string WITHDRAWN = 'Termín je uvolněný, karta termínu se řemeslníkovi stáhne a řemeslník dostal zprávu, že zákazník žádost stáhl. '
        .'Napiš zákazníkovi svými slovy, že mu termín už nedržíš. Řemeslníka se na to neptej.';

    public const string ORIGINAL_STAYS = 'Byl to přesun: původní domluvený termín (appointment_id %s) platí dál, tímhle se nezrušil.';

    public const string AGREED = 'Tenhle čas je domluvený termín zákazníka (appointment_id %s), ne čekající žádost. Nic se neuvolnilo: domluvený termín tímhle nezrušíš. '
        .'Když ho zákazník chce zrušit, řekni mu, že to předáš, a zeptej se řemeslníka přes ask_tradesman.';

    public const string NOT_HELD = 'S tímhle začátkem na řemeslníka nečeká žádný termín zákazníka. Nic se neuvolnilo.';

    public const string HELD_TIMES = 'Na řemeslníka teď čekají termíny zákazníka s těmito začátky: %s. Když zákazník odvolal některý z nich, zavolej nástroj znovu s jeho začátkem.';

    public const string INVALID_TIME = 'starts_at potřebuje čas v ISO 8601 s posunem. Nic se neuvolnilo; oprav ho a zavolej nástroj znovu.';

    public function __construct(private Actions $actions, private TurnNotice $notice, private CustomerAppointments $appointments) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $schema = StrictSchema::object(['starts_at' => ['type' => 'string', 'description' => self::STARTS_AT]]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
    }

    public function riskType(): string
    {
        return WithdrawHeldTime::class;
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
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $done = $this->actions->completed($run->actor(), WithdrawHeldTime::class, $run->idempotencyKey);
        if ($done !== null) {
            return $this->withdrawn($call, $run, $done);
        }
        $start = IsoTimeRange::instant($call->input['starts_at'] ?? null);
        if ($start === null) {
            return ToolOutcome::error(self::INVALID_TIME);
        }
        $held = $this->appointments->startingAt($run->turn, $start, AppointmentState::AwaitingTradesman);
        if ($held === null) {
            return $this->notHeld($run->turn, $start);
        }
        $result = $this->actions->run($run->actor(), new WithdrawHeldTime($held->id, $held->version), $run->idempotencyKey);

        return $result->ok() ? $this->withdrawn($call, $run, $result) : ToolOutcome::fromAction($result, "Nic se neuvolnilo: {$result->reason}");
    }

    /**
     * Na začátek `$start` nečeká žádná žádost zákazníka. Domluvený termín v tom čase Bára pozná a předá ho; jinak dostane
     * začátky čekajících termínů zákazníka, ať trefí ten, který odvolal. Všechno je výsledek s chybou: nic se neprovedlo
     * a s povolením oblasti by „proveď a oznam“ řemeslníkovi hlásil uvolnění, které nenastalo.
     */
    private function notHeld(AssistantTurn $turn, CarbonImmutable $start): ToolOutcome
    {
        $agreed = $this->appointments->startingAt($turn, $start, AppointmentState::Agreed);
        if ($agreed !== null) {
            return ToolOutcome::error(sprintf(self::AGREED, $agreed->id));
        }
        $timezone = CompanyContext::run($turn->companyId, fn () => Company::current()->timezone);
        $starts = array_map(fn (CarbonImmutable $starts) => IsoTimeRange::instantIn($starts, $timezone), array_values($this->appointments->startsInState($turn, AppointmentState::AwaitingTradesman)));

        return ToolOutcome::error($starts === [] ? self::NOT_HELD : self::NOT_HELD.' '.sprintf(self::HELD_TIMES, implode(', ', $starts)));
    }

    /** Stažené (i obnovené) volání: jedna věta řemeslníkovi nad termínem pod klíčem volání a fakta pro model. */
    private function withdrawn(ToolCall $call, ToolRun $run, Result $result): ToolOutcome
    {
        $id = $result->data['appointment_id'] ?? null;
        if (! is_string($id)) {
            throw new LogicException('Stažení termínu nevrátilo jeho ID.');
        }
        $text = (new AppointmentReleased)->noticeText(['reason' => EndReason::Withdrawn->value], null) ?? throw new LogicException('Stažená žádost nemá větu pro řemeslníka.');
        $proposalId = $this->notice->tell($call, $run, $text, 'Zprávu řemeslníkovi o stažené žádosti', new SubjectRef(AppointmentSubject::NAME, $id));
        $original = CompanyContext::run($run->turn->companyId, fn (): ?string => Appointment::query()->find($id)?->replaces_appointment_id);
        $facts = json_encode(['appointment_id' => $id, 'state' => $result->data['state'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $advice = $original === null ? self::WITHDRAWN : self::WITHDRAWN.' '.sprintf(self::ORIGINAL_STAYS, $original);

        return new ToolOutcome($advice."\n".$facts, false, $result->invocationId, $proposalId, $text, reachedTradesman: self::REACHED);
    }
}
