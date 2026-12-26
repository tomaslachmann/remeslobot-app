<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * V noci (22:00–06:00 času firmy) řemeslníkovi od Hlídače nic nepřijde (#2472, zakladatel 26. 12. 2026: „Ano, všechny do
 * rána (Doporučeno)“). Drží to kód: model v testech pokyn poruší a ptá se vždycky. Šev 3 s konzumenty a plánovačem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník napíše ve 2:01, model by se hned zeptal a poslal oznámení | v noci nic, v 6:00 jeden tah, otázka i oznámení jednou |
 * | „ne“ na kartě ve 23:30 a zpráva téhož zákazníka ve 2:00 | ráno oba podněty vezme jeden tah, nic se neztratí |
 * | krok Báry z tahu zákazníka v 5:30 | čeká do 6:00 a pak zbytek své hodiny |
 * | událost, časovač i „podívej se znovu“ | 21:59:59 projde, 22:00 a 5:59:59 čeká, 6:00 projde |
 * | firma v jiném pásmu | hranice je její 22:00 |
 * | porada, kterou si řemeslník dohodl na 5:30 | proběhne v 5:30 |
 *
 * Oznámení kódu po verdiktu jiné stráže: srážka v `CollisionRetriesTest`, změna termínu v `SkippedChangeNoticeTest`.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    CustomerReplyCards::drain();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Plánovač v čase `$at`; vrátí, kolik jobů myšlení nad `$subject` je od začátku testu ve frontě. */
function nightJobsAt(string $at, string $subject): int
{
    Outbound::at($at);
    test()->artisan('assistant:cues')->assertSuccessful();

    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $subject)->count();
}

/** Tah Hlídače, jehož model se vždycky zeptá řemeslníka a pošle mu oznámení. */
function nightTurn(object $test, string $room): void
{
    FakeModel::swap([
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Zákazník píše. Co mu mám říct?'], id: 'call_ask'),
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zákazník v noci psal.'], id: 'call_notice'),
        ReplyTurns::silent(),
    ]);
    Turns::run($test->company, $room, AssistantMode::Watcher);
}

/** @return list<string> co řemeslníkovi přišlo z myšlení */
function nightArrived(object $test, string $room): array
{
    return CompanyContext::run($test->company->id, fn () => array_values(Proposal::query()->where('subject_id', $room)->whereIn('type', ['question', 'notice'])->orderBy('created_at')->pluck('type')->all()));
}

/** @return list<string> podněty, které vezme tah začatý v `$at` */
function nightTake(object $test, string $type, string $subject, string $at): array
{
    $test->travelTo(Appointments::at($at));

    return CompanyActions::run($test->company, new TakeCues($type, $subject, (string) Str::uuid7()))->data['cue_ids'];
}

it('zákazník napíše ve 2:01: řemeslníkovi v noci nic nepřijde, i když by se model ptal, a ráno se podnět vykoná jednou', function () {
    $first = Rooms::sms($this->company, '+420777123456', 'Dobrý den, kape mi baterie.');
    $room = (string) $first->roomId;
    Outbound::silent($this->company, (string) $first->senderPersonId);
    CustomerReplyCards::drain();
    CompanyActions::run($this->company, new TakeCues('room', $room, (string) Str::uuid7()));

    Outbound::at('2026-11-10 02:01');
    Rooms::sms($this->company, '+420777123456', 'Teče to po zdi, co mám dělat?');
    CustomerReplyCards::drain();
    $before = Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $room)->count();
    // I job, který ve frontě čekal z večera, začne v noci naprázdno.
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe([])
        ->and(nightJobsAt('2026-11-10 05:59', $room))->toBe($before);

    expect(nightJobsAt('2026-11-10 06:00', $room))->toBe($before + 1);
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe(['question', 'notice']);

    expect(nightJobsAt('2026-11-10 06:20', $room))->toBe($before + 1);
    nightTurn($this, $room);
    expect(nightArrived($this, $room))->toBe(['question', 'notice']);
});

it('podnět z karty se neztratí po dalším nočním podnětu u téhož zákazníka: ráno je oba vezme jeden tah', function () {
    $reply = CustomerReplyCards::raised($this->company, 'Kolik by stála podlaha v obýváku?', 'Podlaha vyjde zhruba na 30 tisíc.');
    Outbound::at('2026-11-09 23:30');
    CardAnswers::answer($this->scene, $reply['card'], ['decision' => 'decline']);
    $card = (string) Proposals::settledCue($this->company, $reply['card'])?->id;
    Outbound::at('2026-11-10 02:00');
    $night = (string) CompanyActions::run($this->company, new RecordCue('room', $reply['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-10'))->data['cue_id'];

    expect(nightTake($this, 'room', $reply['room'], '2026-11-10 02:01'))->toBe([])
        ->and(nightTake($this, 'room', $reply['room'], '2026-11-10 06:00'))->toContain($card, $night)
        ->and(nightTake($this, 'room', $reply['room'], '2026-11-10 06:01'))->toBe([]);
});

it('vlastní krok z tahu zákazníka v 5:30: noc hodinu odkladu nezkrátí, ani když tah zákazníka ráno už dávno skončil', function () {
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($this->scene->jobId));
    Outbound::at('2026-11-10 05:30');
    // Tah vložený rovnou: jeho čas jinak dávají skutečné hodiny databáze.
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'mode' => AssistantMode::Customer->value, 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => (string) Str::uuid7(), 'agent_version' => 'test-1', 'state' => 'done', 'updated_at' => now()->toIso8601String(),
    ]);
    // Vnořený krok parťáka bez klíče tahu: že patří k tahu zákazníka, se pozná jen podle času.
    $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    CustomerReplyCards::drain();
    $waiting = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('subject_id', $room)->where('status', CueStatus::Pending)->where('kind', CueKind::Event)->pluck('id')->all());

    expect($waiting)->not->toBeEmpty()
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:00'))->toBe([])
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:29'))->toBe([])
        ->and(nightTake($this, 'room', $room, '2026-11-10 06:31'))->toEqualCanonicalizing($waiting);
});

it('hranice noci platí pro každý druh podnětu kromě porady', function (CueKind $kind, string $at, bool $taken) {
    $room = (string) Str::uuid7();
    $this->travelTo(Appointments::at($at));
    $cue = CompanyActions::run($this->company, new RecordCue('room', $room, $kind, "test:{$at}", now()->toIso8601ZuluString('microsecond'), (string) $this->company->today()))->data;

    expect(nightTake($this, 'room', $room, $at))->toBe($taken ? [$cue['cue_id']] : []);
    $stored = CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue['cue_id']));
    expect($stored->status)->toBe($taken ? CueStatus::Thought : CueStatus::Pending);
    if (! $taken) {
        expect($stored->due_at->equalTo(Appointments::at('2026-11-10 06:00')))->toBeTrue()
            ->and((string) $stored->local_date)->toBe('2026-11-10');
    }
})->with(['událost' => CueKind::Event, 'časovač' => CueKind::Timer, 'podívej se znovu' => CueKind::Revisit])
    ->with([
        '21:59:59' => ['2026-11-09 21:59:59', true],
        '22:00' => ['2026-11-09 22:00', false],
        '5:59:59' => ['2026-11-10 05:59:59', false],
        '6:00' => ['2026-11-10 06:00', true],
    ]);

it('noc je v pásmu firmy: v Londýně začíná ve 23:00 pražského času', function () {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->company->id)->update(['timezone' => 'Europe/London']);
    $this->company = Companies::find($this->company->id);
    $room = (string) Str::uuid7();
    $record = fn (string $ref) => CompanyActions::run($this->company, new RecordCue('room', $room, CueKind::Event, $ref, now()->toIso8601ZuluString('microsecond'), '2026-11-09'))->data;

    $this->travelTo(Appointments::at('2026-11-09 22:59'));
    expect($record('test:evening')['wake'])->toBeTrue();
    $this->travelTo(Appointments::at('2026-11-09 23:00'));
    expect($record('test:night')['wake'])->toBeFalse();
});

it('porada v čase, na kterém se s řemeslníkem dohodla, proběhne i před šestou', function () {
    $this->travelTo(Appointments::at('2026-11-09 19:00'));
    Rules::agree($this->company, 'briefing_time', 'company', null, 'Ozvi se v půl šesté.', ['morning' => '05:30', 'evening' => '18:00']);

    expect(nightJobsAt('2026-11-10 05:30', $this->company->id))->toBe(1)
        ->and(nightTake($this, CueSubject::COMPANY, $this->company->id, '2026-11-10 05:30'))->toHaveCount(1);
});
