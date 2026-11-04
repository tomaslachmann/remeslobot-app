<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;

/**
 * Zápisový nástroj registrovaný jen v testu: akce `WriteNote` přes `Actions::run` s klíčem tahu.
 * Text pro model skládá z dat výsledku, takže přehraný výsledek dá stejný text.
 */
final class NoteTool implements TurnTool
{
    /**
     * Režimy nástroje místo výchozích (zákazník a řemeslník); `Turns::registerTestModules()` je vynuluje.
     *
     * @var list<AssistantMode>|null
     */
    public static ?array $modes = null;

    /**
     * Zákazníka volání čte {@see person()} z argumentu `customer_id` (jako nástroj, který načte
     * agregát podle argumentu modelu); jinak žádný. `Turns::registerTestModules()` ho vynuluje.
     */
    public static bool $personFromInput = false;

    public function __construct(private readonly Actions $actions) {}

    public function name(): string
    {
        return 'write_note';
    }

    public function definition(): Tool
    {
        return new Tool('write_note', 'Zapíše poznámku.', '{"type":"object","properties":{"text":{"type":"string"},"customer_id":{"type":"string"}},"required":["text"]}');
    }

    public function riskType(): string
    {
        return WriteNote::class;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        $claimed = self::$personFromInput ? $call->input['customer_id'] ?? null : null;

        // Argument bere, jak přišel: bez ověřeného vstupu tvrdí zákazníka „5“.
        return is_scalar($claimed) ? (string) $claimed : null;
    }

    public function modes(): array
    {
        return self::$modes ?? [AssistantMode::Customer, AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $text = $call->input['text'] ?? '';
        $result = $this->actions->run($run->actor(), new WriteNote(is_string($text) ? $text : ''), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, 'Zapsáno: '.json_encode($result->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
