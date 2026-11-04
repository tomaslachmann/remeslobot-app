<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Proposals\Actions\RaiseProposal;
use LogicException;

/**
 * Předek nástroje, který značku otázky řemeslníkovi jen zdědí ({@see InheritedQuestionTool},
 * review #436 kolo 2 L1). Nikde se neregistruje ani nespouští.
 */
abstract class QuestionToolBase implements TradesmanQuestionTool
{
    public function name(): string
    {
        return 'inherited_question';
    }

    public function definition(): Tool
    {
        return new Tool($this->name(), 'Testovací nástroj se zděděnou značkou.', '{"type":"object","properties":{}}');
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
        throw new LogicException('Testovací nástroj se nespouští.');
    }
}
