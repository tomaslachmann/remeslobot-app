<?php

namespace App\Domain\Ai\Calls;

/**
 * Řádek přehledu záznamů volání modelu ({@see ModelCalls::overview()}): technické údaje bez
 * obsahu. `companyId` je `null` u evalu.
 *
 * @phpstan-type Row object{id: string, company_id: string|null, created_at: string, purpose: string, provider: string, model: string, status: string, input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_short_tokens: int, cache_write_long_tokens: int, cost_microusd: int|null, usage_state: string}
 */
final readonly class CallOverview
{
    public function __construct(
        public string $id,
        public ?string $companyId,
        public string $createdAt,
        public string $purpose,
        public string $provider,
        public string $model,
        public string $status,
        public int $inputTokens,
        public int $outputTokens,
        public int $cacheReadTokens,
        public int $cacheWriteTokens,
        public ?int $costMicroUsd,
        public string $usageState,
    ) {}

    /**
     * @param  Row  $row  řádek funkce `model_call_overview`
     */
    public static function of(object $row): self
    {
        return new self(
            $row->id, $row->company_id, $row->created_at, $row->purpose, $row->provider, $row->model, $row->status,
            $row->input_tokens, $row->output_tokens, $row->cache_read_tokens,
            $row->cache_write_short_tokens + $row->cache_write_long_tokens, $row->cost_microusd, $row->usage_state,
        );
    }
}
