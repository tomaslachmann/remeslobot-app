<?php

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\ToolStepJournal;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\Contents\Text\TextContent;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Kontrakt {@see TurnQuestion::askedIn()} (#345 S3 „otázka z nástroje nahrazuje předání“, Q2;
 * review #379 L2) nad otázkami jednoho tahu: počítá se jen otázka tohoto tahu z volání nástroje,
 * jejíž modul obsahu předání nahrazuje. Obsah, který registr nezná (odebraný nebo přejmenovaný
 * modul), předání nenahradí (fail-closed).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

/** Tah zákazníka v místnosti `$room`; kroky nemá, takže se ptá jen na otázky v `proposals`. */
function questionTurn(Company $company, string $room): AssistantTurn
{
    return new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Customer, RoomSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
}

/**
 * Otázka s obsahem `$payload` k tahu `$turnId`, z volání nástroje (`$toolCallId`), nebo bez něj.
 *
 * @param  array<string, mixed>  $payload
 */
function turnQuestion(Company $company, string $room, string $turnId, array $payload, ?string $toolCallId): string
{
    return Proposals::id(Proposals::send($company, new RaiseProposal(
        QuestionType::NAME, RoomSubject::NAME, $room, $payload, (string) Str::uuid7(), turnId: $turnId, toolCallId: $toolCallId,
        about: About::card(),
    )));
}

const ASKED_TEXT = ['kind' => TextContent::NAME, 'text' => 'Můžu nabídnout čtvrtek?'];

it('nahrazuje předání jen otázka tohoto tahu z volání nástroje s obsahem, který předání nahrazuje', function (Closure $raise, bool $asked) {
    $a = Companies::create('Hájek instalatérství');
    $room = Proposals::room($a);
    $turn = questionTurn($a, $room);

    $raise($a, $room, $turn->id);

    expect(app(TurnQuestion::class)->askedIn($turn))->toBe($asked);
})->with([
    'text z volání tahu' => [fn (Company $a, string $room, string $turn) => turnQuestion($a, $room, $turn, ASKED_TEXT, 'call_ask'), true],
    'text k tahu bez volání nástroje' => [fn (Company $a, string $room, string $turn) => turnQuestion($a, $room, $turn, ASKED_TEXT, null), false],
    'text z volání jiného tahu' => [fn (Company $a, string $room, string $turn) => turnQuestion($a, $room, (string) Str::uuid7(), ASKED_TEXT, 'call_ask'), false],
    'předání (obsah předání nenahrazuje)' => [fn (Company $a, string $room, string $turn) => turnQuestion($a, $room, $turn, [
        'kind' => HandoffContent::NAME, 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false,
    ], 'call_handoff'), false],
    'obsah, který registr nezná' => [function (Company $a, string $room, string $turn) {
        $question = turnQuestion($a, $room, $turn, ASKED_TEXT, 'call_ask');
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $question)->update(['payload' => DB::raw("jsonb_set(payload, '{kind}', '\"retired_content\"')")]);
    }, false],
]);

it('odkaz na otázku, která už čeká, nahrazuje předání s jakýmkoli obsahem, který registr zná', function (?string $kind, bool $asked) {
    $a = Companies::create('Hájek instalatérství');
    $journal = app(TurnJournal::class);
    $turn = $journal->start($a->id, AssistantMode::Customer, RoomSubject::NAME, Proposals::room($a), null, (string) Str::uuid7(), 'test-1');
    app(ToolStepJournal::class)->recordResult($turn, 1, 0, new ToolCall('call_wait', AskTradesmanTool::NAME, '{}'), new ToolOutcome('Čeká.', cards: new ToolCards(pendingQuestion: $kind)), 1);

    expect(app(TurnQuestion::class)->askedIn($turn))->toBe($asked);
})->with([
    'obsah, který sám předání nenahrazuje' => [HandoffContent::NAME, true],
    'obsah, který registr nezná' => ['retired_content', false],
    'volání bez odkazu' => [null, false],
]);
