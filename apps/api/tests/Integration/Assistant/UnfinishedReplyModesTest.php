<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\UnfinishedReply;
use App\Domain\Company\Company;
use App\Domain\Drawer\Searches\DrawerSearchState;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\DrawerSearches;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Odpověď, která neskončila řádně (#1712), v ostatních režimech. Hlídač smí dál mlčet: vynucené rozhodnutí
 * je mlčení. Zákazník po neřádném konci nedostane nic mimo vynucenou odpověď a zálohu `no_customer_reply`.
 * Hledání v šuplíku useknutou větu neuloží, po stropu dostane řemeslník větu zálohy.
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

afterEach(fn () => Turns::repairInserts());

function unfinishedModeCut(string $text): Reply
{
    return new Reply([new Text($text)], StopReason::MaxTokens);
}

/** Místnost, nad kterou čeká jeden podnět pro Hlídače. */
function unfinishedWatchedRoom(Company $company): string
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));

    return $room;
}

/** @return list<array{0: string, 1: string}> druh a důvod rozhodnutí Hlídače */
function unfinishedWatcherDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_decisions')->get(['kind', 'reason'])->map(fn (object $d) => [$d->kind, $d->reason])->all());
}

it('Hlídač s useknutou odpovědí dál mlčí: vynucené rozhodnutí je mlčení, žádná výtka, předání ani zpráva', function (Closure|Reply $forced, string $reason) {
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    $company = Companies::create('Hájek podlahy');
    $room = unfinishedWatchedRoom($company);
    $model = FakeModel::swap([unfinishedModeCut('Zákazník čeká na'), $forced]);

    Turns::run($company, $room, AssistantMode::Watcher);

    expect($model->remaining())->toBe(0)
        ->and(array_map(fn ($prompt) => Str::contains(json_encode($prompt->messages, JSON_UNESCAPED_UNICODE), UnfinishedReply::CUT_REBUKE), $model->prompts()))->toBe([false, false])
        ->and(unfinishedWatcherDecisions($company))->toBe([['silent', $reason]])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(RecordingOutbound::$sent)->toBe([]);
})->with([
    'vynucené mlčení' => [fn () => ReplyTurns::forcedSilence('nothing_new'), 'nothing_new'],
    'useknuté i vynucené' => [fn () => unfinishedModeCut('{"reas'), 'no_decision'],
]);

it('zákazník po useknuté odpovědi nedostane useknutý text: vynucená odpověď, a když ani ta, jen šablona předání', function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $company = Companies::create('Hájek instalatérství');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([unfinishedModeCut('Pošlete fotku bat'), unfinishedModeCut('{"text": "Pošlete')]);

    Turns::run($company, $room);
    [$turn] = Turns::all($company);
    $sent = array_column(Turns::outbound($company, $room), 'body');

    expect($model->remaining())->toBe(0)
        ->and($model->prompts()[1]->outputSchema?->name)->toBe('reply_customer')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->not->toContain('Pošlete')
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', customerNotified: true)]);
});

it('hledání v šuplíku useknutou větu neuloží: Bára ji dostane zpět a dokončenou řemeslník uvidí u hledání', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap([unfinishedModeCut('U Nováka jsi byl naposledy'), Reply::withText('U Nováka jsi byl naposledy v říjnu.')]);

    DrawerSearches::runTurn($scene);

    expect($model->remaining())->toBe(0)
        ->and(DrawerSearches::of($scene, $id)->answer)->toEqual(['sentence' => 'U Nováka jsi byl naposledy v říjnu.', 'records' => []]);
});

it('hledání useknuté i po výtkách: řemeslník dostane větu zálohy, předání nevznikne', function () {
    ['scene' => $scene] = RecordTools::scene();
    $id = DrawerSearches::ask($scene, 'Kdy jsem byl u Nováka?');
    $model = FakeModel::swap(array_fill(0, TurnLoop::MAX_RETURNED_ANSWERS + 2, unfinishedModeCut('U Nováka jsi byl')));

    DrawerSearches::runTurn($scene);
    $search = DrawerSearches::of($scene, $id);

    expect($model->prompts())->toHaveCount(TurnLoop::MAX_RETURNED_ANSWERS + 1)
        ->and($search->state)->toBe(DrawerSearchState::Failed)
        ->and($search->answer)->toEqual(['sentence' => DrawerSearches::FALLBACK, 'records' => []])
        ->and(Turns::handoffs($scene->company))->toBe([])
        ->and(Turns::all($scene->company)[0]->error)->toBeNull();
});
