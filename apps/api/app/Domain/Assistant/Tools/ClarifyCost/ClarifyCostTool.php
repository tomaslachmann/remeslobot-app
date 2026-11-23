<?php

namespace App\Domain\Assistant\Tools\ClarifyCost;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Costs\Actions\ClarifyCost;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Upřesnění nákladu z účtenky (#504 B2): `clarify_cost(cost_id, …)`. Na nejasné údaje z `read_receipt` se Bára
 * doptá sama (otázkou v rozhovoru, na zakázku klidně kartou s možnostmi); co řemeslník odpoví, pochopí model
 * (ADR 0041) a pošle ve struktuře. Kód údaje jen ověří a doplní akcí {@see ClarifyCost}: přečtený údaj se nepřepíše.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class ClarifyCostTool implements TurnTool
{
    public const string NAME = 'clarify_cost';

    /** TODO(#746): text pro model bez evalu; ověřený živým během v #504 B2. */
    private const string DESCRIPTION = 'Doplní náklad z účtenky o údaje, které read_receipt nepřečetl jistě (seznam nejasných dostaneš ve výsledku read_receipt). '
        .'Zavolej ho, až ti je řemeslník řekne; pošli jen to, co řekl, ostatní nech null. Přečtené údaje se tím nemění. '
        .'Zakázka: pošli job_id jedné z jeho zakázek, nebo overhead true, když účtenka k žádné zakázce nepatří (režie).';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"cost_id":{"type":"string","description":"cost_id z výsledku read_receipt."},'
        .'"supplier":{"type":["string","null"],"description":"Prodejce, jak ho řekl řemeslník; jinak null."},'
        .'"purchased_on":{"type":["string","null"],"description":"Den nákupu RRRR-MM-DD; jinak null."},'
        .'"total":{"type":["integer","null"],"minimum":1,"description":"Celková částka v nejmenší jednotce měny (1 000 Kč = 100000); jinak null."},'
        .'"currency":{"type":["string","null"],"description":"Měna jako kód ISO 4217 (CZK, EUR); jinak null."},'
        .'"job_id":{"type":["string","null"],"description":"ID zakázky, ke které účtenka patří; jinak null."},'
        .'"overhead":{"type":"boolean","description":"true, když účtenka nepatří k žádné zakázce (režie); jinak false."}'
        .'},"required":["cost_id","supplier","purchased_on","total","currency","job_id","overhead"]}';

    public const string CLARIFIED = 'Náklad je upřesněný.';

    public const string STILL_UNCLEAR = ' Pořád chybí: %s.';

    public const string NOT_FOUND = 'Tenhle náklad tu není. Použij cost_id z výsledku read_receipt; když ho nemáš, zavolej read_receipt se stejným file_id znovu, účtenku podruhé nečte ani nezapíše.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return ClarifyCost::class;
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
        $input = $call->input;
        $costId = $input['cost_id'] ?? null;
        $jobId = $input['job_id'] ?? null;
        if (! is_string($costId) || ! Str::isUuid($costId) || ($jobId !== null && (! is_string($jobId) || ! Str::isUuid($jobId)))) {
            return ToolOutcome::error(is_string($costId) && Str::isUuid($costId) ? 'Zakázka tu není. Použij job_id ze zakázek řemeslníka.' : self::NOT_FOUND);
        }
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) ? $input[$key] : null;
        $clarify = new ClarifyCost(
            strtolower($costId), $text('supplier'), $text('purchased_on'), is_int($input['total'] ?? null) ? $input['total'] : null,
            $text('currency'), $jobId === null ? null : strtolower($jobId), ($input['overhead'] ?? false) === true,
        );
        try {
            $result = $this->actions->run($run->actor(), $clarify, $run->idempotencyKey);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, (string) $result->reason);
        }
        $remaining = $result->data['unclear'] ?? [];

        return ToolOutcome::fromAction($result, self::CLARIFIED.(is_array($remaining) && $remaining !== [] ? sprintf(self::STILL_UNCLEAR, implode(', ', array_filter($remaining, is_string(...)))) : ''));
    }
}
