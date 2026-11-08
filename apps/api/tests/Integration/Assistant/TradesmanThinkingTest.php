<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Tradesman\Thinking\TurnThinking;
use App\Domain\Assistant\Tools\FreeTime\FreeTimeTool;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\RecordingStream;

/*
 * Přemýšlení Báry v rozhovoru (#705): co napsala před voláním nástroje jde jako `thinking_delta`
 * a uloží se k její odpovědi s délkou, aby sbalený řádek fungoval i po návratu do rozhovoru.
 * Tah zapisuje kroky a záznamy volání vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

const THINKING_FREE_TIME = ['from' => '2026-11-10', 'to' => '2026-11-10'];

it('text před nástrojem jde jako přemýšlení, text po posledním nástroji jako odpověď', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        Reply::withToolCall(FreeTimeTool::NAME, THINKING_FREE_TIME, text: 'Mrknu do kalendáře na zítřek.'),
        Reply::withText('Zítra máš volno odpoledne.'),
    ]);

    expect(RecordingStream::messages())->toBe([
        'thinking_delta:Mrknu do kalendáře na zítřek.',
        'done:tool_call',
        'text_delta:Zítra máš volno odpoledne.',
        'done:end_turn',
    ]);
});

it('přemýšlení se uloží k odpovědi a API ho vrátí i s délkou', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        Reply::withToolCall(FreeTimeTool::NAME, THINKING_FREE_TIME, text: 'Mrknu do kalendáře.'),
        Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-11', 'to' => '2026-11-11']),
        Reply::withToolCall(FreeTimeTool::NAME, ['from' => '2026-11-12', 'to' => '2026-11-12'], text: 'Ještě čtvrtek.'),
        Reply::withText('Volno máš ve čtvrtek.'),
    ]);

    $entries = TradesmanTurns::api($scene);
    $answer = end($entries);

    expect($answer)->kind->toBe('text_assistant')->text->toBe('Volno máš ve čtvrtek.')
        // Text obou volání s textem, volání bez textu nic nepřidá.
        ->and($answer['thinking']['text'])->toBe("Mrknu do kalendáře.\n\nJeště čtvrtek.")
        ->and($answer['thinking']['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($entries[0]['thinking'])->toBeNull();
});

it('tah bez nástroje přemýšlení nemá, tah s nástrojem bez textu také ne', function (array $replies) {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', $replies);

    $entries = TradesmanTurns::api($scene);

    expect(end($entries)['thinking'])->toBeNull()
        ->and(array_filter(RecordingStream::messages(), fn (string $message) => str_starts_with($message, 'thinking_delta')))->toBe([]);
})->with([
    'bez nástroje' => [fn () => [Reply::withText('Zítra máš volno.')]],
    'nástroj bez textu' => [fn () => [Reply::withToolCall(FreeTimeTool::NAME, THINKING_FREE_TIME), Reply::withText('Zítra máš volno.')]],
]);

it('délka je od začátku tahu do začátku posledního volání modelu, psaní odpovědi se nepočítá', function () {
    $scene = Appointments::scene();
    TradesmanTurns::ask($scene, 'Kdy mám zítra volno?', [
        function (): Reply {
            usleep(30_000);

            return Reply::withToolCall(FreeTimeTool::NAME, THINKING_FREE_TIME, text: 'Mrknu do kalendáře.');
        },
        function (): Reply {
            usleep(30_000);

            return Reply::withText('Zítra máš volno.');
        },
    ]);
    [$row] = Turns::all($scene->company);
    $started = CarbonImmutable::parse($row->created_at);
    $steps = CompanyContext::run($scene->company->id, fn () => DB::table('assistant_turn_steps')->where('turn_id', $row->id)->orderBy('seq')->get());
    $lastReply = $steps->where('kind', 'model_reply')->last();
    $lastCallStart = CarbonImmutable::parse($steps->where('seq', '<', $lastReply->seq)->last()->created_at);
    $turn = CompanyContext::run($scene->company->id, fn () => TurnRecord::query()->whereKey($row->id)->firstOrFail()->turn());

    $duration = app(TurnThinking::class)->of($turn)?->durationMs;

    expect($duration)->toBe((int) round($started->diffInMilliseconds($lastCallStart)))
        ->toBeGreaterThanOrEqual(30)
        ->toBeLessThan((int) round($started->diffInMilliseconds(CarbonImmutable::parse($lastReply->created_at))));
});

it('záznam odpovědi s neplatným přemýšlením rozhovor odmítne', function (array $thinking) {
    $kind = new TextAssistantKind;

    expect(fn () => $kind->validate(new EntryContent(['text' => 'Zítra máš volno.', 'thinking' => $thinking])))->toThrow(Rejection::class);
})->with([
    'bez textu' => [['duration_ms' => 1]],
    'bez délky' => [['text' => 'Mrknu.']],
    'záporná délka' => [['text' => 'Mrknu.', 'duration_ms' => -1]],
    'navíc' => [['text' => 'Mrknu.', 'duration_ms' => 1, 'x' => 1]],
]);

it('záznam odpovědi bez přemýšlení i s ním projde', function (array $body) {
    expect(fn () => (new TextAssistantKind)->validate(new EntryContent($body)))->not->toThrow(Rejection::class);
})->with([
    'bez' => [['text' => 'Zítra máš volno.']],
    's přemýšlením' => [['text' => 'Zítra máš volno.', 'thinking' => ['text' => 'Mrknu.', 'duration_ms' => 1]]],
]);
