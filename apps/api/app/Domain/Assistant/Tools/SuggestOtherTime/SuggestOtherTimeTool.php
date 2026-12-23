<?php

namespace App\Domain\Assistant\Tools\SuggestOtherTime;

use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\FollowUpAppointments;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Question\Contents\AppointmentRequest\RequestContent;
use App\Domain\Proposals\Types\Question\Contents\AppointmentTime\TimeContent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;

/**
 * Jiný čas podržení `suggest_other_time(parts)` (#1073, zakladatel 14. 11. 2026: „Bára navrhne čas sama
 * (Recommended)“): řemeslník u podržení ťukl „Jiný čas“ nebo odpověděl vlastními slovy ({@see RequestContent}),
 * nebo čas z karty opravil vlastními slovy ({@see TimeContent}), a Bára z rozhovoru a z kalendáře vybere čas a dá ho řemeslníkovi na kartu.
 * Zákazníkovi ho nabídne, až ho řemeslník potvrdí a podržení se na něj přesune.
 *
 * Projde jen v navazujícím tahu ({@see TurnSources}) ke kartě, která odkazuje na jedno podržení čekající
 * na řemeslníka; které podržení to je, říká karta, ne argument modelu. Čas ověří stejná kontrola jako
 * podržení ({@see OfferedTimes}, z kalendáře a s lhůtou v budoucnu), přesouvané podržení svůj čas neblokuje. Čas, který
 * se kryje s jiným čekajícím termínem pracovníka, nenavrhne ({@see LostHolds::pendingAgainstAt()}): řemeslník
 * srážku na kartě nevidí a po přesunu by ji nic nezachytilo (review #1081, S1).
 *
 * Čas, ve kterém by řemeslník nestihl cestu ({@see ReachableTimes::fits()}, #143), nenavrhne, když ho vybrala Bára. Když ho
 * řekl řemeslník, platí a karta ho jen upozorní (`misses_travel` v {@see TimeContent}; zakladatel 23. 12. 2026: „Můj čas
 * platí, Bára jen upozorní (Doporučeno)“). Kdo čas vybral, říká model v `chosen_by`; řemeslníkův může být jen v tahu po
 * odpovědi, ve které něco řekl vlastními slovy ({@see FollowUpAppointments::tradesmanWords()}), ne po ťuknutí na „Jiný čas“.
 * Třída nástroje je „otázka řemeslníkovi“ ({@see TradesmanQuestionTool}): volání jen položí kartu.
 *
 * Schéma není strict: strict schémata režimu customer jsou na stropu velikosti gramatiky (`SchemaBudget::MAX_SCHEMA_SIZE`)
 * a `chosen_by` by ho překročilo; vstup ověří brána (krok `tool_input`) a časy znovu nástroj.
 *
 * TODO(#746): eval sada zatím neumí navazující tah; chybí v ní případ „Jiný čas“ u podržení (#1073).
 */
final readonly class SuggestOtherTimeTool implements TradesmanQuestionTool
{
    public const string NAME = 'suggest_other_time';

    /** Hodnoty `chosen_by`: čas řekl řemeslník, nebo ho vybrala Bára (i podle přání zákazníka). */
    public const string BY_TRADESMAN = ActorKind::Tradesman->value;

    public const string BY_ASSISTANT = ActorKind::Assistant->value;

    private const string CHOSEN_BY = 'Kdo ten čas vybral. tradesman: řemeslník ho v odpovědi sám řekl, i s hodinou. '
        .'assistant: vybíráš ho ty, i když podle přání zákazníka nebo když řemeslník řekl jen den či část dne.';

    private const string DESCRIPTION = 'Jen u vstupu from tradesman_answer, když řemeslník u podrženého termínu chce jiný čas (ťukl propose, nebo to napsal vlastními slovy), '
        .'nebo opravil vlastními slovy čas z tvé karty. Když jiný čas nechce, nevolej ho. Vyber čas, který se podle rozhovoru hodí zákazníkovi '
        .'a podle list_free_slots je volný, a dej ho řemeslníkovi na kartu k potvrzení. Když čas řekl sám řemeslník, dej na kartu ten jeho. Zákazníkovi ho zatím neslibuj.';

    public const string ASKED = 'Karta s tím časem čeká na řemeslníka. Když zákazníkovi teď píšeš, řekni mu, že jiný čas ověřuješ, bez konkrétního času; nabídneš mu ho, až ho řemeslník potvrdí.';

    public const string NOT_HERE = 'Jiný čas navrhuješ jen v navazujícím tahu, když řemeslník u podrženého termínu požádal o jiný čas.';

    public const string NOT_WAITING = 'Ten termín už na řemeslníka nečeká, jiný čas k němu nenavrhneš. Řekni zákazníkovi po pravdě, jak to je, nebo se zeptej řemeslníka.';

    public const string COLLIDES = 'Ten čas se kryje s jiným čekajícím termínem řemeslníka (podržení nebo nabídka jinému zákazníkovi). Nic se nenavrhlo; vyber jiný čas.';

    public const string NO_TRAVEL = 'Ten čas navrhnout nejde: v kalendáři je volno, ale řemeslník by v něm nestihl cestu k zákazníkovi nebo od něj. Zákazníkovi o cestě neříkej, nanejvýš že ten čas nevychází. Nic se nenavrhlo; vyber čas z free_slots, když tu jsou, nebo jiný volný čas z list_free_slots.';

    /** Rada k odmítnutí, když čas označil za svůj, ale řemeslník v odpovědi sám něco řekl. */
    public const string SAID_BY_TRADESMAN = 'Když tenhle čas řekl sám řemeslník, zavolej nástroj znovu s chosen_by tradesman.';

    public const string INVALID_TIME = 'Části času potřebují začátek a konec v ISO 8601 s posunem, začátek před koncem. Nic se nenavrhlo; oprav čas a zavolej nástroj znovu.';

    public function __construct(private TurnQuestion $question, private FollowUpAppointments $followUps) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $time = ['type' => 'string', 'description' => 'ISO 8601 s posunem, např. 2026-11-10T09:00:00+01:00.'];
        $schema = StrictSchema::object([
            'parts' => ['type' => 'array', 'description' => 'Části nového času po sobě; zaměření má jednu.', 'items' => StrictSchema::object(['starts_at' => $time, 'ends_at' => $time])],
            'chosen_by' => ['type' => 'string', 'enum' => [self::BY_TRADESMAN, self::BY_ASSISTANT], 'description' => self::CHOSEN_BY],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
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
        // Zdroje tahu až tady: jejich graf vede zpět ke katalogu nástrojů a v konstruktoru by vznikl cyklus.
        if (! app(TurnSources::class)->of($run->turn)->followsUp()) {
            return ToolOutcome::error(self::NOT_HERE);
        }
        $parts = IsoTimeRange::listFromFields($call->input['parts'] ?? null);
        if ($parts === null) {
            return ToolOutcome::error(self::INVALID_TIME);
        }
        $checked = CompanyContext::run($run->turn->companyId, fn () => $this->content($run, $parts));
        if (is_string($checked)) {
            return ToolOutcome::error($checked);
        }
        [$appointment, $content, $tradesmanSpoke] = $checked;

        // Cesta volá síť, proto až po transakci firmy.
        if (! app(ReachableTimes::class)->fits($run->turn->companyId, $appointment->worker_user_id, $parts, $appointment->job_id, $appointment->ownTimeIds())) {
            $his = ($call->input['chosen_by'] ?? null) === self::BY_TRADESMAN;
            if (! $tradesmanSpoke || ! $his) {
                return ToolOutcome::error(self::noTravel($run->turn->companyId, $appointment, $parts[0], $tradesmanSpoke ? ' '.self::SAID_BY_TRADESMAN : ''));
            }
            $content['misses_travel'] = true;
        }

        return $this->question->ask($call, $run, $content, self::ASKED);
    }

    /** Odmítnutí kvůli cestě s časy, které řemeslník místo přesouvaného podržení stihne. */
    private static function noTravel(string $companyId, Appointment $appointment, TimeRange $wanted, string $advice): string
    {
        $slots = app(ReachableTimes::class)->insteadOf($companyId, $appointment->worker_user_id, $appointment->kind, $wanted, $appointment->job_id, $appointment->id);
        $timezone = CompanyContext::run($companyId, fn () => Company::current()->timezone);

        return $slots === [] ? self::NO_TRAVEL.$advice : self::NO_TRAVEL.$advice."\n".json_encode(['free_slots' => array_map(fn (TimeRange $slot): array => IsoTimeRange::toFieldsIn($slot, $timezone), $slots)], JSON_THROW_ON_ERROR);
    }

    /**
     * Podržení a obsah karty, nebo instruktivní chyba: podržení z karty, na kterou tah navazuje, a nový čas ověřený
     * jako u podržení; třetí hodnota říká, jestli řemeslník v odpovědi něco řekl vlastními slovy. Čte ve firmě tahu.
     *
     * @param  non-empty-list<TimeRange>  $parts
     * @return array{Appointment, array<string, mixed>, bool}|string
     */
    private function content(ToolRun $run, array $parts): array|string
    {
        $appointment = $this->followUps->movedHold($run->turn);
        if ($appointment === null) {
            return self::NOT_WAITING;
        }
        try {
            app(OfferedTimes::class)->check(app(Parties::class)->of($run->actor()), $appointment->worker_user_id, $appointment->kind, $parts, $appointment->ownTimeIds());
        } catch (Rejection $rejection) {
            return "Ten čas navrhnout nejde: {$rejection->getMessage()} Nic se nenavrhlo; vyber jiný volný čas z list_free_slots.";
        }
        if (app(LostHolds::class)->pendingAgainstAt($appointment, $parts) !== []) {
            return self::COLLIDES;
        }
        $timezone = Company::current()->timezone;

        return [$appointment, [
            'kind' => TimeContent::NAME,
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $parts),
            'held_parts' => $appointment->facts($timezone)['parts'],
        ], $this->followUps->tradesmanWords($run->turn) !== null];
    }
}
