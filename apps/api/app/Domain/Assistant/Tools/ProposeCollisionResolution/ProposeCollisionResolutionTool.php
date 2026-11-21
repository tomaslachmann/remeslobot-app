<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution;

use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Illuminate\Support\Str;

/**
 * Návrh řešení srážky dvou zákazníků `propose_collision_resolution(appointment_id, other_appointment_id, other_time,
 * reason)` (#352, rozhodnutí orchestrátora 22. 11. 2026, D1). Zakladatel 3. 11. 2026: „Navrhnout optimalni reseni
 * a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz vse“. Kdo čas dostane a co nabídnout druhému,
 * rozhoduje Hlídač v myšlení podle všeho, co ví (ADR 0041); kód hlídá jen srážku, volný nabízený čas a pořadí
 * kroků ({@see CollisionResolution}).
 *
 * Řešení se nikdy neprovede bez řemeslníka, ani s povolením oblasti termínů: třída rizika je „vždy na potvrzení“
 * (`AlwaysConfirm`), brána volání vždy navrhne a kartu složí {@see defer()}. Po souhlasu provede exekutor návrhů
 * přesně kroky z karty. Když řemeslník řekne, co změnit, další myšlení navrhne upravenou kartu.
 */
final readonly class ProposeCollisionResolutionTool implements AlwaysConfirm, TurnTool
{
    public const string NAME = 'propose_collision_resolution';

    public const int MAX_REASON_LENGTH = 300;

    public const string ONLY_PROPOSE = 'Řešení srážky jde jen navrhnout, provede ho řemeslník svým souhlasem.';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Když dva zákazníci chtějí stejný čas (dva čekající termíny se kryjí), navrhni řemeslníkovi, jak srážku vyřešit: '
        .'kdo čas dostane a co nabídnout druhému. Vezmi v potaz všechno, co víš: kdo byl dřív, co zákazníci řekli a jak spěchají, '
        .'co má řemeslník ten den a kdy má volno. Řemeslník řešení schválí, nebo řekne, co změnit; bez něj se nic nestane.';

    /** TODO(#143): s dojezdy vybírat jiný čas i podle vzdálenosti od domu a ostatních zakázek dne. */
    private const string OTHER_TIME = 'Jiný čas pro druhého zákazníka, jen volný čas z kalendáře řemeslníka (části termínu v ISO 8601 s posunem). '
        .'Vynech, když mu jiný čas teď nenabízíš: o sporný čas přijde a jiné časy mu nabídneš potom.';

    public function __construct(private CollisionResolution $resolution) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        $part = ['type' => 'object', 'properties' => ['starts_at' => ['type' => 'string'], 'ends_at' => ['type' => 'string']], 'required' => ['starts_at', 'ends_at'], 'additionalProperties' => false];

        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'appointment_id' => ['type' => 'string', 'maxLength' => 120, 'description' => 'ID termínu, který sporný čas dostane.'],
                'other_appointment_id' => ['type' => 'string', 'maxLength' => 120, 'description' => 'ID druhého termínu srážky, který o sporný čas přijde.'],
                'other_time' => ['type' => 'array', 'items' => $part, 'description' => self::OTHER_TIME],
                'reason' => ['type' => 'string', 'maxLength' => self::MAX_REASON_LENGTH, 'description' => 'Proč je tohle řešení nejlepší, jednou větou pro řemeslníka.'],
            ],
            'required' => ['appointment_id', 'other_appointment_id', 'reason'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    /** Karta řešení, nebo výsledek pro model, proč nevznikla (termín nenajdu, srážka není, čas není volný). */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        $reason = trim(self::text($call->input['reason'] ?? null));
        if ($reason === '') {
            return ToolOutcome::error(self::NOT_PROPOSED.'chybí reason, proč je to nejlepší řešení.');
        }
        $offer = array_key_exists('other_time', $call->input) ? IsoTimeRange::listFromFields($call->input['other_time']) : null;
        if (array_key_exists('other_time', $call->input) && $offer === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'other_time potřebuje části se začátkem a koncem v ISO 8601 s posunem.');
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

        return CompanyContext::run($run->turn->companyId, function () use ($call, $offer, $reason, $subject): Deferral|ToolOutcome {
            $winner = self::appointment($call->input['appointment_id'] ?? null);
            $loser = self::appointment($call->input['other_appointment_id'] ?? null);
            if ($winner === null || $loser === null || $winner->id === $loser->id) {
                return ToolOutcome::error(self::NOT_PROPOSED.'potřebuju dvě různá ID termínů ze složky.');
            }
            $resolution = $this->resolution->of($winner, $loser, $offer);
            if (is_string($resolution)) {
                return ToolOutcome::error(self::NOT_PROPOSED.$resolution);
            }
            [$command, $sentence] = $resolution;

            return new Deferral($subject, "{$sentence} {$reason}", $command);
        });
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return ToolOutcome::error(self::ONLY_PROPOSE);
    }

    /** Termín ve firmě z kontextu; ID, které UUID není (jméno, čas), žádný termín nenajde. */
    private static function appointment(mixed $id): ?Appointment
    {
        return is_string($id) && Str::isUuid($id) ? Appointment::query()->find($id) : null;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
