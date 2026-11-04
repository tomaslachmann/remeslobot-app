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
use LogicException;

/**
 * Nástroj registrovaný jen v testu katalogu: se značkou otázky řemeslníkovi tvrdí bráně typ
 * rizika `$riskType` (review #379 L1). Hlídá, že značka s jiným typem než návrh třídu otázky
 * nedá; nespouští se.
 */
final readonly class MarkedQuestionTool implements TradesmanQuestionTool
{
    /**
     * @param  class-string  $riskType
     */
    public function __construct(private string $name, private string $riskType) {}

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): Tool
    {
        return new Tool($this->name, 'Testovací nástroj se značkou otázky řemeslníkovi.', '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return $this->riskType;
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
        throw new LogicException('Testovací nástroj katalogu se nespouští.');
    }
}
