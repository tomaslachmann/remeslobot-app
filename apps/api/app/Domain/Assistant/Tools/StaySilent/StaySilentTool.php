<?php

namespace App\Domain\Assistant\Tools\StaySilent;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecidesTurn;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Tools\AnswerSchemaTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;

/**
 * Hlídač se rozhodl, že se teď neozve (CONTEXT: Rozhodnutí; #1092, ADR 0044): `stay_silent(reason)`
 * zapíše rozhodnutí `silent` a nic víc. Žádný krok v deníku, žádná zpráva, žádný podnět. Jestli
 * mlčet, posoudí Bára; kód jen zapíše, proč (pevný výčet důvodů). Mlčení nikdy neznamená souhlas.
 * Zapisuje jen rozhodnutí (třída rizika Free, {@see RecordDecision}). Rozhodnutí končí tah.
 *
 * Je to nástroj na odpověď Hlídače ({@see AnswerSchemaTool}, #1094): tah bez rozhodnutí i tah na stropu volání
 * dostane jedno vynucené volání s jeho schématem, takže vynucené rozhodnutí je mlčení s důvodem.
 */
final readonly class StaySilentTool implements AnswerSchemaTool
{
    use DecidesTurn;

    public const string NAME = 'stay_silent';

    private const string DESCRIPTION = 'Zavolej, když se teď nikomu ozývat nemáš: nic nového, už je to vyřízené, čekáš na zákazníka nebo na řemeslníka, '
        .'je mimo hodiny nebo ti to zakazuje dohoda. Nikomu nic nepošleš a tím končíš. Mlčení není souhlas.';

    public const string SILENT = 'Zapsáno, že se neozýváš. Nic dalšího nedělej.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'reason' => DecisionReason::schemaProperty(),
        ]), StrictSchema::JSON_FLAGS));
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->earlier($run) ?? $this->decide($call, $run, DecisionKind::Silent);
    }

    private function recorded(): string
    {
        return self::SILENT;
    }
}
