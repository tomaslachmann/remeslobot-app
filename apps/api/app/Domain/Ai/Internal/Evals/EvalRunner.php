<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Internal\Pricing;
use App\Domain\Ai\Model;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Usage;

/**
 * Pustí případy proti portu {@see Model} (tedy proti modelu z konfigurace) a sestaví report.
 * Každý případ je jedno volání; volání nástrojů se hodnotí, ale nespouští.
 *
 * @phpstan-type CaseResult array{id: string, passed: bool, failures: list<string>, latency_ms: int, input_tokens: int, output_tokens: int, cost_microusd: int|null, text: string, tool_calls: list<string>}
 * @phpstan-type Report array{model: string, driver: string, started_at: string, summary: array{total: int, passed: int, failed: int, cost_microusd: int|null}, cases: list<CaseResult>}
 */
final readonly class EvalRunner
{
    public function __construct(
        private Model $model,
        private Pricing $pricing,
    ) {}

    /**
     * @param  list<EvalCase>  $cases
     * @return Report
     */
    public function run(array $cases, string $modelId, string $driver): array
    {
        $startedAt = now()->toIso8601String();
        $results = array_map(fn (EvalCase $case) => $this->runCase($case, $modelId), $cases);

        $passed = count(array_filter($results, fn (array $result) => $result['passed']));
        $costs = array_column($results, 'cost_microusd');

        return [
            'model' => $modelId,
            'driver' => $driver,
            'started_at' => $startedAt,
            'summary' => [
                'total' => count($results),
                'passed' => $passed,
                'failed' => count($results) - $passed,
                'cost_microusd' => in_array(null, $costs, true) ? null : array_sum($costs),
            ],
            'cases' => $results,
        ];
    }

    /**
     * @return CaseResult
     */
    private function runCase(EvalCase $case, string $modelId): array
    {
        $started = hrtime(true);

        try {
            $reply = $this->model->reply(new Prompt(
                system: $case->system,
                messages: $case->messages,
                purpose: 'eval',
                tools: $case->tools,
            ));
        } catch (ModelFailed $e) {
            return $this->result($case, ["volání selhalo: {$e->getMessage()}"], $started, new Usage, null, '', []);
        }

        return $this->result(
            $case,
            $case->expect->failures($reply),
            $started,
            $reply->usage,
            $this->pricing->microUsd($modelId, $reply->usage),
            $reply->text(),
            array_map(fn ($call) => $call->name, $reply->toolCalls()),
        );
    }

    /**
     * @param  list<string>  $failures
     * @param  list<string>  $toolCalls
     * @return CaseResult
     */
    private function result(EvalCase $case, array $failures, int|float $started, Usage $usage, ?int $cost, string $text, array $toolCalls): array
    {
        return [
            'id' => $case->id,
            'passed' => $failures === [],
            'failures' => $failures,
            'latency_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'input_tokens' => $usage->inputTokens,
            'output_tokens' => $usage->outputTokens,
            'cost_microusd' => $cost,
            'text' => $text,
            'tool_calls' => $toolCalls,
        ];
    }
}
