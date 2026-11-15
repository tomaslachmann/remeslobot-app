<?php

namespace App\Domain\Assistant\Tools\StaySilent;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionToolOutcome;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Support\Tenancy\CompanyContext;

/**
 * Hlídač se rozhodl, že se teď neozve (CONTEXT: Rozhodnutí; #1092, ADR 0044): `stay_silent(reason)`
 * zapíše rozhodnutí `silent` a nic víc. Žádný krok v deníku, žádná zpráva, žádný podnět. Jestli
 * mlčet, posoudí Bára; kód jen zapíše, proč (pevný výčet důvodů). Mlčení nikdy neznamená souhlas.
 * Zapisuje jen rozhodnutí (třída rizika Free, {@see RecordDecision}). Rozhodnutí končí tah ({@see DecisionToolOutcome}).
 */
final readonly class StaySilentTool implements TurnTool
{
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
            'reason' => ['type' => 'string', 'enum' => DecisionReason::choosable(), 'description' => 'Proč se neozýváš: nothing_new, already_handled, waiting_for_customer, waiting_for_tradesman, outside_hours, agreement_forbids, other.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return RecordDecision::class;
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
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $localDate = CompanyContext::run($run->turn->companyId, fn (): string => TurnClock::now()->toDateString());
        $result = app(Actions::class)->run($run->actor(), new RecordDecision(
            $run->turn->id, $run->turn->subjectType, $run->turn->subjectId, DecisionKind::Silent,
            DecisionReason::fromModel($call->input['reason'] ?? null),
            $localDate,
        ), $run->idempotencyKey);

        return DecisionToolOutcome::of($result, self::SILENT);
    }
}
