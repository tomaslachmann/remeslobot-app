<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\RunAssistantTurn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;

/*
 * Lhůta opakování jobů tahu (#1093, review S3): fronta `retryUntil()` uloží do payloadu při odeslání,
 * takže zpožděné kolo řetězu selhání musí mít lhůtu od chvíle, kdy začne platit, jinak ho worker
 * ukončí dřív, než ho spustí. Skutečná databázová fronta.
 */

uses(CleanDatabase::class);

it('zpožděný job tahu má lhůtu opakování od chvíle, kdy začne platit', function (Closure $job, int $delay) {
    // Lhůtu i `available_at` počítá fronta každou svým voláním hodin; na přelomu sekundy by se rozešly.
    $this->freezeSecond();
    config(['queue.default' => 'database']);
    $company = (string) Str::uuid7();
    $subject = (string) Str::uuid7();

    dispatch($job($company, $subject))->delay($delay);

    $row = DB::table('queue_jobs')->orderByDesc('id')->first();
    $payload = json_decode((string) $row?->payload, true);

    expect($payload['retryUntil'] ?? null)->toBeGreaterThanOrEqual((int) $row?->available_at + RunAssistantTurn::RETRY_MINUTES * 60)
        ->and($payload['retryUntil'] ?? null)->toBeLessThanOrEqual((int) $row?->available_at + RunAssistantTurn::RETRY_MINUTES * 60 + 5);
})->with([
    'tah, kolo 4' => [fn (string $company, string $subject) => new RunAssistantTurn($company, 'room', $subject, AssistantMode::Watcher, 4)],
    'úklid' => [fn (string $company, string $subject) => new RecoverAssistantTurn($company, 'room', $subject, AssistantMode::Watcher, round: 4)],
    'navazující tah' => [fn (string $company, string $subject) => new RunFollowUpTurn($company, 'room', $subject, AssistantMode::Customer, (string) Str::uuid7(), 4)],
])->with([
    'bez zpoždění' => [0],
    'zpoždění kola 4' => [RecoverAssistantTurn::delayAfter(4)],
]);

it('okno řetězu pro plánovač pokryje zpoždění všech kol i lhůtu, kterou job kola dostane ve frontě', function () {
    $this->freezeSecond();
    config(['queue.default' => 'database']);
    $last = RecoverAssistantTurn::ROUNDS - 1;

    dispatch(new RunAssistantTurn((string) Str::uuid7(), 'room', (string) Str::uuid7(), AssistantMode::Watcher, $last))->delay(RecoverAssistantTurn::delayAfter($last));

    $row = DB::table('queue_jobs')->orderByDesc('id')->first();
    $lifetime = (int) (json_decode((string) $row?->payload, true)['retryUntil'] ?? 0) - (int) $row?->available_at;
    $delays = array_sum(array_map(RecoverAssistantTurn::delayAfter(...), range(1, $last)));

    expect($lifetime)->toBeGreaterThan(0)
        ->and(RecoverAssistantTurn::chainSeconds())->toBeGreaterThanOrEqual($delays + $lifetime);
});
