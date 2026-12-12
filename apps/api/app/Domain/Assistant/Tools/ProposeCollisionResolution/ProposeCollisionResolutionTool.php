<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\CollisionResolutionContent;
use App\Domain\Proposals\Types\Question\Contents\CollisionResolution\PendingResolutions;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use Illuminate\Support\Str;

/**
 * Návrh řešení srážky dvou zákazníků `propose_collision_resolution(appointment_id, other_appointment_id, other_time,
 * reason)` (#352, rozhodnutí orchestrátora 22. 11. 2026, D1). Zakladatel 3. 11. 2026: „Navrhnout optimalni reseni
 * a zeptat se jestli souhlasi nebo co chce zmenit zase brat v potaz vse“. Kdo čas dostane a co nabídnout druhému,
 * rozhoduje Hlídač v myšlení podle všeho, co ví (ADR 0041); kód hlídá jen srážku, nabízený čas (volný v kalendáři,
 * #1709) a pořadí kroků ({@see CollisionResolution}).
 *
 * Nástroj jen položí řemeslníkovi otázku s řešením (třída rizika je založení návrhu, jako `ask_for_decision`);
 * řešení se provede, až když na kartě zvolí „accept“, a to i s povolením oblasti termínů. Po souhlasu provede
 * exekutor návrhů přesně kroky z karty ({@see CollisionResolutionContent}). Když řemeslník odpoví vlastními
 * slovy, co změnit, probudí to myšlení (#1178) a to navrhne upravenou kartu. K jedné srážce čeká nejvýš jedna
 * karta, ať ji založilo myšlení nad místností kteréhokoli ze zákazníků ({@see PendingResolutions}): čekající kartu
 * model dostane a může ji vzít zpátky. Karta nese větu z kroků (`text`) a důvod od modelu (`reason`) zvlášť.
 *
 * Nabízený čas se ověří za aktéra tahu ({@see CollisionResolution::of()}). Nástroj má jen Hlídač a `FollowsTradesmanAnswer`
 * neimplementuje, takže aktér je vždy Bára (`chosen_by: assistant`). Kdyby ho nástroj dostal (#1927), čas vybraný modelem
 * po odpovědi řemeslníka by se ověřil za řemeslníka, tedy bez kalendáře, proti řádku 1 tabulky #1709 (review #1943):
 * pak stranu, která čas vybrala, brát z toho, že čas vybral model, ne z aktéra tahu.
 *
 * TODO(#192): pokyn, který řemeslník napíše do Rozhovoru mimo kartu, se k myšlení nad srážkou zatím nedostane.
 */
final readonly class ProposeCollisionResolutionTool implements TurnTool
{
    public const string NAME = 'propose_collision_resolution';

    public const int MAX_REASON_LENGTH = 300;

    /** Výsledek pro model: odpověď ještě nemá. */
    public const string ASKED = 'Řešení čeká na řemeslníka, bez jeho souhlasu se nic neprovedlo. Odpověď ti přijde jako další vstup.';

    private const string NOT_PROPOSED = 'Nic se nenavrhlo: ';

    /** Pro model, když k jednomu z obou termínů už karta řešení čeká; `%s` je ID karty, druhé `%s` její věta. */
    public const string ALREADY_PROPOSED = 'K jednomu z těch termínů už u řemeslníka čeká karta řešení srážky (id %s: %s). Druhou nezakládej, '
        .'odpověď přijde z ní; když víš něco nového, vezmi ji zpátky a navrhni novou.';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Když dva zákazníci chtějí stejný čas (dva čekající termíny se kryjí), navrhni řemeslníkovi, jak srážku vyřešit: '
        .'kdo čas dostane a co nabídnout druhému. Vezmi v potaz všechno, co víš: kdo byl dřív, co zákazníci řekli a jak spěchají, '
        .'co má řemeslník ten den a kdy má volno. Řemeslník řešení schválí, nebo řekne, co změnit; bez něj se nic nestane.';

    /** TODO(#143): s dojezdy vybírat jiný čas i podle vzdálenosti od domu a ostatních zakázek dne. */
    private const string OTHER_TIME = 'Jiný čas pro druhého zákazníka, jen volný čas z kalendáře řemeslníka (části termínu v ISO 8601 s posunem). '
        .'Vynech, když mu jiný čas teď nenabízíš: o sporný čas přijde a jiné časy mu nabídneš potom.';

    public function __construct(
        private CollisionResolution $resolution,
        private TurnQuestion $question,
        private PendingResolutions $pending,
    ) {}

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
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    /** Karta s řešením, nebo výsledek pro model, proč nevznikla (termín nenajdu, srážka není, čas není volný). */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $reason = trim(self::text($call->input['reason'] ?? null));
        if ($reason === '') {
            return ToolOutcome::error(self::NOT_PROPOSED.'chybí reason, proč je to nejlepší řešení.');
        }
        $offer = array_key_exists('other_time', $call->input) ? IsoTimeRange::listFromFields($call->input['other_time']) : null;
        if (array_key_exists('other_time', $call->input) && $offer === null) {
            return ToolOutcome::error(self::NOT_PROPOSED.'other_time potřebuje části se začátkem a koncem v ISO 8601 s posunem.');
        }
        $content = CompanyContext::run($run->turn->companyId, function () use ($call, $run, $offer, $reason): array|string|ToolOutcome {
            $winner = self::appointment($call->input['appointment_id'] ?? null);
            $loser = self::appointment($call->input['other_appointment_id'] ?? null);
            if ($winner === null || $loser === null || $winner->id === $loser->id) {
                return 'potřebuju dvě různá ID termínů ze složky.';
            }
            $card = $this->pending->of($winner->id, $loser->id);
            if ($card !== null) {
                // Odkaz na existující kartu tah nezajistil: `pendingQuestion` by ji počítal k tématu (review #1343, L2).
                return new ToolOutcome(sprintf(self::ALREADY_PROPOSED, $card->id, self::text($card->payload['text'] ?? null)));
            }
            $resolution = $this->resolution->of($run->actor(), $winner, $loser, $offer);
            if (is_string($resolution)) {
                return $resolution;
            }
            [$command, $sentence] = $resolution;

            return [
                'kind' => CollisionResolutionContent::NAME, 'text' => $sentence, 'reason' => $reason,
                'appointment_id' => $winner->id, 'version' => $winner->version,
                'other_appointment_id' => $loser->id, 'other_version' => $loser->version,
                'command' => ['type' => $command->name, 'input' => $command->input],
            ];
        });

        return match (true) {
            is_string($content) => ToolOutcome::error(self::NOT_PROPOSED.$content),
            $content instanceof ToolOutcome => $content,
            default => $this->question->ask($call, $run, $content, self::ASKED),
        };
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
