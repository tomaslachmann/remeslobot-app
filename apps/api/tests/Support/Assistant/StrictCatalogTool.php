<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Strict nástroj zákaznického režimu jen pro test rozpočtu schémat (katalog i start aplikace); `$unions` je
 * počet nullable polí (unionů) v jeho schématu, `$strict` = `false` dělá nestrict nástroj.
 */
readonly class StrictCatalogTool implements TurnTool
{
    public function __construct(private string $name, private int $unions = 0, private bool $strict = true) {}

    public function name(): string
    {
        return $this->name;
    }

    public function definition(): Tool
    {
        $properties = [];
        foreach ($this->unions > 0 ? range(1, $this->unions) : [] as $i) {
            $properties["pole_{$i}"] = ['type' => ['string', 'null']];
        }
        $schema = json_encode(['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false]);

        return new Tool($this->name, 'Test rozpočtu.', (string) $schema, strict: $this->strict);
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
}
