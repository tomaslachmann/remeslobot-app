<?php

namespace App\Domain\Assistant\Tools\RevisitAt;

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
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Hlídač se k věci vrátí později (CONTEXT: Rozhodnutí; #1092, ADR 0044): `revisit_at(when, reason)`
 * zapíše rozhodnutí `revisit` a založí podnět `revisit` s časem `when`, nad subjektem tahu. Kdy se
 * vrátit, posoudí Bára; kód čte jen strukturovaný čas (ISO 8601 s posunem pásma firmy), nikdy
 * slova. Čas musí být v budoucnosti. Subjekt je vždy ten tahu, argument ho nemění, a akce navíc
 * ověří, že patří téže firmě ({@see RecordDecision}).
 */
final readonly class RevisitAtTool implements TurnTool
{
    public const string NAME = 'revisit_at';

    private const string DESCRIPTION = 'Zavolej, když se teď nikomu ozývat nemáš, ale má smysl se k věci vrátit později '
        .'(čekáš na odpověď, termín ještě nepřišel, řemeslník je zítra v práci). Nikomu nic nepošleš a tím končíš. V zadaný čas dostaneš podnět a znovu se zamyslíš.';

    public const string RECORDED = 'Zapsáno, k věci se v zadaný čas vrátíš. Nic dalšího nedělej.';

    public const string BAD_TIME = 'Čas „when“ nejde přečíst nebo už byl. Pošli budoucí okamžik ve formátu ISO 8601 s posunem pásma firmy (například 2026-11-10T09:00:00+01:00).';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'when' => ['type' => 'string', 'description' => 'Kdy se k věci vrátit: budoucí okamžik v ISO 8601 s posunem pásma firmy, například 2026-11-10T09:00:00+01:00.'],
            'reason' => ['type' => 'string', 'enum' => DecisionReason::choosable(), 'description' => 'Proč se teď neozýváš: nothing_new, already_handled, waiting_for_customer, waiting_for_tradesman, outside_hours, agreement_forbids, other.'],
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
        // Obnovené volání vezme uložený výsledek dřív, než čas znovu posoudí: mezitím mohl uplynout.
        $earlier = app(Actions::class)->completed($run->actor(), RecordDecision::class, $run->idempotencyKey);
        if ($earlier !== null) {
            return DecisionToolOutcome::of($earlier, self::RECORDED);
        }
        $when = self::when($call->input['when'] ?? null);
        if ($when === null) {
            return ToolOutcome::error(self::BAD_TIME);
        }
        $localDate = CompanyContext::run($run->turn->companyId, fn (): string => $when->setTimezone(TurnClock::timezone()->name)->toDateString());
        $result = app(Actions::class)->run($run->actor(), new RecordDecision(
            $run->turn->id, $run->turn->subjectType, $run->turn->subjectId, DecisionKind::Revisit,
            DecisionReason::fromModel($call->input['reason'] ?? null),
            $localDate,
            $when->toIso8601ZuluString('microsecond'),
        ), $run->idempotencyKey);

        return DecisionToolOutcome::of($result, self::RECORDED);
    }

    /** Budoucí okamžik, nebo `null`. Čas s posunem pásma je strukturovaný údaj, ne čeština. */
    private static function when(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            $when = CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }

        return $when->isFuture() ? $when : null;
    }
}
