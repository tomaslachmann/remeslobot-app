<?php

use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\RefreshDatabaseAsOwner;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseAsOwner::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Integration');

/**
 * Zavolá port modelu za firmu tak, jak to dělá tah parťáka: v actingFor firmy, bez transakce.
 *
 * @param  (Closure(Event): void)|null  $onEvent
 */
function callModelFor(Company $company, Prompt $prompt, ?Closure $onEvent = null): Reply
{
    return CompanyContext::actingFor($company->id, fn () => app(Model::class)->reply($prompt, $onEvent));
}

/*
 * Streamovaná odpověď Messages API (SSE) pro testy adaptéru proti Http::fake.
 */

/**
 * @param  list<array<string, mixed>>  $events
 */
function sse(array $events): string
{
    return implode('', array_map(
        fn (array $event) => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_UNESCAPED_UNICODE)."\n\n",
        $events,
    ));
}

/**
 * @return list<array<string, mixed>>
 */
function textTurnEvents(string $text): array
{
    return [
        ['type' => 'message_start', 'message' => [
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => 50, 'output_tokens' => 1],
        ]],
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
        ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn', 'stop_sequence' => null], 'usage' => ['output_tokens' => 10]],
        ['type' => 'message_stop'],
    ];
}
