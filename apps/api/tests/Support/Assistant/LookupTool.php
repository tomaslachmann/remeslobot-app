<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use RuntimeException;

/**
 * Čtecí nástroj registrovaný jen v testu. `$crashOnce` nechá první spuštění spadnout výjimkou
 * jako pád workeru uprostřed nástrojů; `$killOnce` zabije proces workeru (SIGKILL).
 */
final class LookupTool implements TurnTool
{
    /** @var list<string> klíče idempotence, se kterými nástroj běžel */
    public static array $runs = [];

    public static bool $crashOnce = false;

    public static bool $killOnce = false;

    public function name(): string
    {
        return 'lookup';
    }

    public function definition(): Tool
    {
        return new Tool('lookup', 'Přečte stav.', '{"type":"object","properties":{}}');
    }

    public function modes(): array
    {
        return [AssistantMode::Customer, AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        self::$runs[] = $run->idempotencyKey;

        if (self::$killOnce) {
            self::$killOnce = false;
            posix_kill(getmypid(), SIGKILL);
        }
        if (self::$crashOnce) {
            self::$crashOnce = false;

            throw new RuntimeException('Worker spadl uprostřed nástrojů.');
        }

        return new ToolOutcome('Stav: vše v pořádku.');
    }
}
