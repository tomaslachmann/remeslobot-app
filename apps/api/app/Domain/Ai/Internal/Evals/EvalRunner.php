<?php

namespace App\Domain\Ai\Internal\Evals;

use App\Domain\Ai\Internal\ModelCall;
use App\Domain\Ai\Internal\RecordingModel;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;

/**
 * Pustí případy proti portu {@see Model} (tedy proti modelu z konfigurace) a sestaví report.
 * Každý případ je jedno volání; volání nástrojů se hodnotí, ale nespouští. Latenci a cenu
 * bere z měření záznamu volání, takže report a záznam se nerozejdou.
 *
 * @phpstan-type CaseResult array{id: string, passed: bool, failures: list<string>, latency_ms: int, input_tokens: int, output_tokens: int, cost_microusd: int|null, text: string, tool_calls: list<string>}
 * @phpstan-type Report array{model: string, driver: string, started_at: string, summary: array{total: int, passed: int, failed: int, cost_microusd: int|null}, cases: list<CaseResult>}
 */
final readonly class EvalRunner
{
    public function __construct(
        private RecordingModel $model,
    ) {}

    /**
     * @param  list<EvalCase>  $cases
     * @return Report
     */
    public function run(array $cases, string $modelId, string $driver): array
    {
        $startedAt = now()->toIso8601String();
        $results = array_map($this->runCase(...), $cases);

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
    private function runCase(EvalCase $case): array
    {
        $call = $this->model->measure(new Prompt(
            system: $case->system,
            messages: $case->messages,
            purpose: ModelCall::EVAL,
            tools: $case->tools,
        ));
        $reply = $call->reply;
        $failures = $reply === null ? ["volání selhalo: {$call->error?->getMessage()}"] : $case->expect->failures($reply);

        return [
            'id' => $case->id,
            'passed' => $failures === [],
            'failures' => $failures,
            'latency_ms' => $call->latencyMs,
            'input_tokens' => $reply->usage->inputTokens ?? 0,
            'output_tokens' => $reply->usage->outputTokens ?? 0,
            'cost_microusd' => $call->costMicroUsd,
            'text' => $reply?->text() ?? '',
            'tool_calls' => array_map(fn ($toolCall) => $toolCall->name, $reply?->toolCalls() ?? []),
        ];
    }
}
