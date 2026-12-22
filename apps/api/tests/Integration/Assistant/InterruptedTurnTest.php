<?php

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\TurnFailed;
use Illuminate\Support\Facades\Http;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Conversations;
use Tests\Support\ModelCallRecords;

/*
 * Přerušený stream v tahu řemeslníka (#83): kus odpovědi už převzalo relé streamu (`TurnRelay`), takže se volání samo
 * nezopakuje a tah dokončí další pokus jobu. Řemeslník dostane jednu odpověď se zpožděním, useknutý text ani předání ne.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    config(['ai.driver' => 'anthropic', 'ai.model' => 'claude-haiku-5-5', 'ai.anthropic.api_key' => 'test-anthropic-key', 'ai.anthropic.max_retries' => 2]);
});

it('stream přerušený uprostřed textu dokončí další pokus jobu: jedna odpověď, žádné předání', function () {
    $scene = Appointments::scene();
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => 'Ahoj Báro.']);
    $streams = [
        sse(array_slice(textTurnEvents('Ahoj, co pro te'), 0, 3)),
        sse(textTurnEvents('Ahoj, co pro tebe můžu udělat?')),
    ];
    // Za odpovědí tahu může přijít její kontrola; projde.
    Http::fake(['https://api.anthropic.com/v1/messages' => function () use (&$streams) {
        return Http::response(array_shift($streams) ?? sse(textTurnEvents(ReplyTurns::checkPasses()->text())), 200, ['Content-Type' => 'text/event-stream']);
    }]);
    $job = new RunAssistantTurn($scene->company->id, ConversationTurnSubject::NAME, $scene->workerId, AssistantMode::Tradesman);

    expect(fn () => $job->handle(app(AssistantTurns::class)))->toThrow(TurnFailed::class)
        // Useknutý text relé zahodí, aplikace se dozví jen konec volání.
        ->and(RecordingStream::messages())->toBe(['error:provider']);
    $job->handle(app(AssistantTurns::class));

    $answers = array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'));
    expect($answers)->toBe([['text_assistant', ['text' => 'Ahoj, co pro tebe můžu udělat?']]])
        ->and(ModelCallRecords::all()->where('purpose', Prompt::PURPOSE_TURN)->pluck('status')->values()->all())->toBe(['failed', 'ok'])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company))->toHaveCount(1)
        ->and(Turns::all($scene->company)[0]->state)->toBe('done');
});
