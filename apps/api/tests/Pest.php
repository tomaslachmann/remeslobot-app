<?php

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Stream\Event;
use App\Domain\Ai\Tool;
use App\Domain\Company\Company;
use App\Domain\Subscriptions\Payments\SubscriptionPayments;
use App\Support\Tenancy\CompanyContext;
use PHPUnit\Util\ExcludeList;
use Tests\Support\PersonalData;
use Tests\Support\RefreshDatabaseAsOwner;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabaseAsOwner::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Integration');

// Tyto scénáře výslovně vyvolávají konec zkoušky nebo selhání platby (#318).
pest()->beforeEach(function () {
    config([SubscriptionPayments::CONFIG => true]);
})->in(
    'Integration/Appointments/SkippedChangeNoticeTest.php',
    'Integration/Assistant/CollisionRetriesTest.php',
    'Integration/Assistant/CueCapsTest.php',
    'Integration/Assistant/Dossier/DossierContentsTest.php',
    'Integration/Assistant/ReducedModeTurnTest.php',
    'Integration/Company/ReducedModeReturnTest.php',
    'Integration/Company/ReducedModeSwitchTest.php',
    'Integration/Rooms/InboxReducedModeLaterTurnsTest.php',
    'Integration/Rooms/InboxReducedModeTest.php',
    'Integration/SpendingCap/CompanySpendingCapTest.php',
    'Integration/SpendingCap/SpendNoticesTest.php',
);

// opis/json-schema zkouší regex v `pattern` přes `@preg_match`; potlačené varování je záměr
// knihovny (neplatný regex = neplatné schéma), ne chyba testu.
ExcludeList::addDirectory(dirname(__DIR__).'/vendor/opis/json-schema/src');

/**
 * Události, log ani payload nenesou osobní údaje (ADR 0040): žádný z `$values` se v hodnotě
 * neobjeví celý, telefon v žádném tvaru ({@see PersonalData}).
 *
 * @param  list<string>  $values
 */
expect()->extend('toContainNoPersonalData', function (array $values) {
    $found = PersonalData::found($this->value, $values);

    expect($found)->toBe([], 'Obsahuje osobní údaje: '.implode(', ', $found));

    return $this;
});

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
 * Celá zpráva Messages API s danými bloky a důvodem zastavení.
 *
 * @param  list<array<string, mixed>>  $blocks  události bloků (`content_block_*`)
 * @return list<array<string, mixed>>
 */
function stoppedEvents(string $stopReason, array $blocks, int $inputTokens = 10, int $outputTokens = 5): array
{
    return [
        ['type' => 'message_start', 'message' => [
            'id' => 'msg_2', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-5-5', 'content' => [],
            'stop_reason' => null, 'stop_sequence' => null, 'usage' => ['input_tokens' => $inputTokens, 'output_tokens' => 1],
        ]],
        ...$blocks,
        ['type' => 'message_delta', 'delta' => ['stop_reason' => $stopReason, 'stop_sequence' => null], 'usage' => ['output_tokens' => $outputTokens]],
        ['type' => 'message_stop'],
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function textTurnEvents(string $text): array
{
    return stoppedEvents('end_turn', [
        ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
        ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => $text]],
        ['type' => 'content_block_stop', 'index' => 0],
    ], inputTokens: 50, outputTokens: 10);
}

/**
 * Nástroj, kterým parťák předá dotaz řemeslníkovi.
 */
function handOverTool(): Tool
{
    return new Tool('hand_to_tradesman', 'Předá dotaz řemeslníkovi.', '{"type": "object", "properties": {"summary": {"type": "string"}}, "required": ["summary"], "additionalProperties": false}');
}

/**
 * @param  list<Message>  $messages
 */
function handOverPrompt(array $messages = []): Prompt
{
    return new Prompt(
        system: 'Jsi Bára, AI asistentka instalatéra.',
        messages: $messages ?: [Message::user('Kape mi baterie, kolik stojí výměna?')],
        purpose: 'test',
        tools: [handOverTool()],
    );
}
