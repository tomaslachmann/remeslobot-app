<?php

namespace App\Domain\Assistant\Tools\SuggestOtherTime;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Booking\LostHolds;
use App\Domain\Appointments\Booking\OfferedTimes;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Sources\TurnSources;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\ProposalTypes;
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
 * podržení ({@see OfferedTimes}, z kalendáře a po lhůtě), přesouvané podržení svůj čas neblokuje. Čas, který
 * se kryje s jiným čekajícím termínem pracovníka, nenavrhne ({@see LostHolds::pendingAgainstAt()}): řemeslník
 * srážku na kartě nevidí a po přesunu by ji nic nezachytilo (review #1081, S1).
 * Třída nástroje je „otázka řemeslníkovi“ ({@see TradesmanQuestionTool}): volání jen položí kartu.
 *
 * TODO(#746): eval sada zatím neumí navazující tah; chybí v ní případ „Jiný čas“ u podržení (#1073).
 */
final readonly class SuggestOtherTimeTool implements TradesmanQuestionTool
{
    public const string NAME = 'suggest_other_time';

    private const string DESCRIPTION = 'Jen u vstupu from tradesman_answer, když řemeslník u podrženého termínu chce jiný čas (ťukl propose, nebo to napsal vlastními slovy), '
        .'nebo opravil vlastními slovy čas z tvé karty. Když jiný čas nechce, nevolej ho. Vyber čas, který se podle rozhovoru hodí zákazníkovi '
        .'a podle list_free_slots je volný, a dej ho řemeslníkovi na kartu k potvrzení. Zákazníkovi ho zatím neslibuj.';

    public const string ASKED = 'Karta s tím časem čeká na řemeslníka. Zákazníkovi ho nabídneš, až ho řemeslník potvrdí; do té doby mu žádný čas neslibuj.';

    public const string NOT_HERE = 'Jiný čas navrhuješ jen v navazujícím tahu, když řemeslník u podrženého termínu požádal o jiný čas.';

    public const string NOT_WAITING = 'Ten termín už na řemeslníka nečeká, jiný čas k němu nenavrhneš. Řekni zákazníkovi po pravdě, jak to je, nebo se zeptej řemeslníka.';

    public const string COLLIDES = 'Ten čas se kryje s jiným čekajícím termínem řemeslníka (podržení nebo nabídka jinému zákazníkovi). Nic se nenavrhlo; vyber jiný čas.';

    public const string INVALID_TIME = 'Části času potřebují začátek a konec v ISO 8601 s posunem, začátek před koncem. Nic se nenavrhlo; oprav čas a zavolej nástroj znovu.';

    public function __construct(private TurnQuestion $question, private TurnFollowUps $followUps, private ProposalTypes $types) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $time = ['type' => 'string', 'description' => 'ISO 8601 s posunem, např. 2026-11-10T09:00:00+01:00.'];
        $schema = StrictSchema::object([
            'parts' => ['type' => 'array', 'description' => 'Části nového času po sobě; zaměření má jednu.', 'items' => StrictSchema::object(['starts_at' => $time, 'ends_at' => $time])],
        ]);

        return new Tool(self::NAME, self::DESCRIPTION, json_encode($schema, StrictSchema::JSON_FLAGS), strict: true);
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
        $content = CompanyContext::run($run->turn->companyId, fn () => $this->content($run, $parts));

        return is_string($content) ? ToolOutcome::error($content) : $this->question->ask($call, $run, $content, self::ASKED);
    }

    /**
     * Obsah karty, nebo instruktivní chyba: podržení z karty, na kterou tah navazuje, a nový čas ověřený
     * jako u podržení. Čte ve firmě tahu.
     *
     * @param  non-empty-list<TimeRange>  $parts
     * @return array<string, mixed>|string
     */
    private function content(ToolRun $run, array $parts): array|string
    {
        $appointment = $this->heldAppointment($run->turn);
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

        return [
            'kind' => TimeContent::NAME,
            'appointment_id' => $appointment->id,
            'version' => $appointment->version,
            'parts' => array_map(fn (TimeRange $part) => IsoTimeRange::toFieldsIn($part, $timezone), $parts),
        ];
    }

    /** Podržení čekající na řemeslníka, na které odkazuje karta navazujícího tahu; jiná karta žádné nemá. */
    private function heldAppointment(AssistantTurn $turn): ?Appointment
    {
        $proposalId = $this->followUps->of($turn);
        $proposal = $proposalId === null ? null : Proposal::query()->find($proposalId);
        try {
            $ids = $proposal === null ? [] : ($this->types->find($proposal->type)?->appointmentIds($proposal) ?? []);
        } catch (Rejection) {
            return null;
        }

        return count($ids) === 1
            ? Appointment::query()->whereKey($ids[0])->where('state', AppointmentState::AwaitingTradesman->value)->first()
            : null;
    }
}
