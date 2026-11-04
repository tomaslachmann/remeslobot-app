<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use Tests\Support\Proposals\YesNoContent;

/**
 * Nástroj registrovaný jen v testu, který položí otázku s obsahem s výchozími vlastnostmi
 * ({@see YesNoContent}, předání nenahrazuje) přes sdílené {@see TurnQuestion}: místo pro
 * poznámku `note_from_customer` z G3, jejíž obsah předání nenahrazuje (#345 Q2).
 */
final readonly class NoteQuestionTool implements TurnTool
{
    public const string NAME = 'test_note_question';

    public const string ASKED = 'Poznámka čeká na řemeslníka.';

    public function __construct(private TurnQuestion $question) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Zapíše řemeslníkovi poznámku od zákazníka.', '{"type":"object","properties":{"text":{"type":"string"}},"required":["text"]}');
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
        return $this->question->ask($call, $run, ['kind' => 'test_yes_no', 'text' => $call->input['text'] ?? null], self::ASKED);
    }
}
