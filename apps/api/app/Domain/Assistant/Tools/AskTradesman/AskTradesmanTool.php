<?php

namespace App\Domain\Assistant\Tools\AskTradesman;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\QuestionType;

/**
 * Otázka řemeslníkovi `ask_tradesman(question, options)` (návrh §2.3, #345, #226): z volání vznikne
 * otázka větou parťáka (`{"kind": "text", "text", "options"?}`) k subjektu tahu. Subjekt dává režim
 * tahu (`subjectId`), nikdy argument modelu. Otázka sama nic neslibuje zákazníkovi ani nemění
 * data mimo návrhy, proto je volná ve všech režimech, kde ji návrh má (řemeslník, zákazník,
 * telefon, Hlídač). Návrh nese klíč volání, takže obnovený tah druhou otázku nepoloží.
 */
final readonly class AskTradesmanTool implements TurnTool
{
    public const string NAME = 'ask_tradesman';

    private const string SCHEMA = '{"type":"object","properties":{"question":{"type":"string","description":"Otázka pro řemeslníka, jednou větou."},"options":{"type":"array","items":{"type":"string"},"description":"Možné odpovědi, ze kterých řemeslník vybere; řemeslník smí odpovědět i vlastními slovy."}},"required":["question"]}';

    public const string ASKED = 'Otázka čeká na řemeslníka. Nic dalšího se neprovedlo.';

    public function __construct(
        private Proposals $proposals,
        private TurnSubjects $subjects,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Položí otázku řemeslníkovi, třeba s možnostmi odpovědi. Použij, když bez jeho rozhodnutí nemůžeš pokračovat.', self::SCHEMA);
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
        return [AssistantMode::Tradesman, AssistantMode::Customer, AssistantMode::Phone, AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $turn = $run->turn;
        $result = $this->proposals->raise($run->actor(), new RaiseProposal(
            type: QuestionType::NAME,
            subjectType: $this->subjects->get($turn->subjectType)->proposalSubject(),
            subjectId: $turn->subjectId,
            payload: $this->content($call->input),
            idempotencyKey: $run->idempotencyKey,
            turnId: $turn->id,
            toolCallId: $call->id,
            agentVersion: $turn->agentVersion,
        ));
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok() && is_string($proposalId)
            ? new ToolOutcome(self::ASKED, actionInvocationId: $result->invocationId, proposalId: $proposalId)
            : ToolOutcome::fromAction($result, "Otázku nešlo položit: {$result->reason}");
    }

    /**
     * Obsah otázky z ověřeného vstupu; prázdný seznam možností je jako žádné možnosti.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function content(array $input): array
    {
        $options = $input['options'] ?? [];

        return ['kind' => TextContent::NAME, 'text' => $input['question'] ?? null, ...($options === [] ? [] : ['options' => $options])];
    }
}
