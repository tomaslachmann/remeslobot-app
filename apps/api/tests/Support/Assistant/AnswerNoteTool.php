<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\AnswerSchemaTool;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use Illuminate\Database\LostConnectionException;

/**
 * Nástroj na odpověď registrovaný jen v testu vynucené odpovědi (#1068): strict schéma s jedním textem,
 * zapamatuje si klíč a text každého spuštění. `$fails` = vrátí chybu (kontrola v nástroji neprošla),
 * `$crashes` nechá tolik dalších spuštění spadnout jako pád workeru (výjimka infrastruktury, #1713), `$endsTurn` tah ukončí.
 */
final class AnswerNoteTool implements AnswerSchemaTool, Free
{
    public const string NAME = 'answer_note';

    /** @var list<array{key: string, text: mixed}> */
    public static array $runs = [];

    public static bool $fails = false;

    public static int $crashes = 0;

    /** Spuštění tah ukončí ({@see ToolOutcome::$endsTurn}). */
    public static bool $endsTurn = false;

    public static function reset(): void
    {
        self::$runs = [];
        self::$fails = false;
        self::$crashes = 0;
        self::$endsTurn = false;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Odpoví.', '{"type":"object","properties":{"text":{"type":"string"}},"required":["text"],"additionalProperties":false}', strict: true);
    }

    public function riskType(): string
    {
        return self::class;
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
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        self::$runs[] = ['key' => $run->idempotencyKey, 'text' => $call->input['text'] ?? null];

        if (self::$crashes > 0) {
            self::$crashes--;

            throw new LostConnectionException('Worker spadl uprostřed odpovědi.');
        }

        return self::$fails ? ToolOutcome::error('Odpověď neprošla kontrolou.') : new ToolOutcome('Odesláno.', endsTurn: self::$endsTurn);
    }
}
