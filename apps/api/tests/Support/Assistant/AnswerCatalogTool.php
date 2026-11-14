<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AnswerSchemaTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;

/**
 * Strict nástroj na odpověď zákaznického režimu s daným počtem nullable polí (unionů) jen pro test
 * rozpočtu schémat: nástroj i schéma odpovědi mají stejné schéma.
 */
final readonly class AnswerCatalogTool implements AnswerSchemaTool
{
    public function __construct(private int $unions) {}

    public function name(): string
    {
        return 'answer_catalog';
    }

    public function definition(): Tool
    {
        return new Tool($this->name(), 'Test rozpočtu.', $this->schema(), strict: true);
    }

    public function answerSchema(): OutputSchema
    {
        return new OutputSchema($this->name(), $this->schema());
    }

    public function riskType(): string
    {
        return LookupTool::class;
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
        return new ToolOutcome('');
    }

    private function schema(): string
    {
        $properties = [];
        foreach (range(1, $this->unions) as $i) {
            $properties["pole_{$i}"] = ['type' => ['string', 'null']];
        }

        return (string) json_encode([
            'type' => 'object',
            'properties' => (object) $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ]);
    }
}
