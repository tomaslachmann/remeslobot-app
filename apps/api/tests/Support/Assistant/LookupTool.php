<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use Illuminate\Database\LostConnectionException;

/**
 * Čtecí nástroj registrovaný jen v testu. `$crashes` nechá tolik dalších spuštění spadnout
 * výjimkou infrastruktury jako pád workeru uprostřed nástrojů (jádro ji nechá propadnout jobu, #1713); `$killOnce` zabije proces workeru (SIGKILL).
 */
final class LookupTool implements Free, TurnTool
{
    /** @var list<string> klíče idempotence, se kterými nástroj běžel */
    public static array $runs = [];

    public static int $crashes = 0;

    public static bool $killOnce = false;

    /** @var list<string> texty výsledků dalších spuštění, v pořadí; po vyčerpání výchozí „Stav: vše v pořádku.“ */
    public static array $texts = [];

    /** Výsledek, který se v paměti nástrojů nepřehraje, jen vstup se značkou (#1663: třeba podezření z karantény). */
    public static bool $inputOnly = false;

    /** Zákazník, o kterém nástroj tvrdí, že čte jeho data ({@see person()}); `null` = žádný. */
    public static ?string $person = null;

    public function name(): string
    {
        return 'lookup';
    }

    public function definition(): Tool
    {
        return new Tool('lookup', 'Přečte stav.', '{"type":"object","properties":{}}');
    }

    /** Čtecí nástroj nese třídu rizika sám. */
    public function riskType(): string
    {
        return self::class;
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return self::$person;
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
        if (self::$crashes > 0) {
            self::$crashes--;

            throw new LostConnectionException('Worker spadl uprostřed nástrojů.');
        }

        $outcome = new ToolOutcome(array_shift(self::$texts) ?? 'Stav: vše v pořádku.');

        return self::$inputOnly ? $outcome->inputOnly() : $outcome;
    }
}
