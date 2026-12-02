<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\ReturnedAssignment;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\DatabaseClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Hranice paměti nástrojů v rozhovoru se zákazníkem (#1662): rozhodnutí zakladatele 27. 11. 2026 „jen z téhož
 * rozhovoru s týmž zákazníkem; nic z rozhovoru řemeslníka ani jiných zákazníků“. Každá hranice má test, který
 * spadne bez jejího filtru: rozhovor (místnost), zákazník tahu (`scope_person_id`), režim a hranice místnosti
 * (přiřazení a jeho vrácení). Cizí firmu hlídá RLS (`ToolMemoryBoundaryTest`). Dřívější tahy jiného zákazníka nebo
 * režimu v téže místnosti zakládá {@see ToolMemories::recordedTurn()} přímo v databázi; tak to skutečný běh neudělá,
 * ale kdyby se filtr ztratil, musí to test poznat.
 */

uses(CleanDatabase::class);

const BOUNDARY_PHONE = '777123456';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->openJobs = Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_jobs');
});

afterEach(fn () => Turns::repairInserts());

/** Dřívější tah režimu `$mode` v místnosti `$room` se záznamem `$result` pod zákazníkem `$person`, odpověď na první zprávu místnosti. */
function boundaryEarlier(Appointments $scene, string $room, AssistantMode $mode, ?string $person, string $result): void
{
    $first = (string) CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('room_id', $room)->orderBy('id')->value('id'));
    ToolMemories::recordedTurn($scene->company, $mode, RoomTurnSubject::NAME, $room, $person, 'list_open_jobs', $result, lastInputId: $first);
}

it('výsledek z rozhovoru se zákazníkem A se v tahu se zákazníkem B téže firmy neobjeví, A ho dostane', function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    $other = $scene->otherCustomer('602111222');
    ToolMemories::customerSays($scene->company, BOUNDARY_PHONE, 'Jak to vypadá s mou zakázkou?', $this->openJobs);
    TimeTravel::to($this, '2026-11-09 10:04');

    $b = ToolMemories::customerSays($scene->company, '602111222', 'A co moje zakázka?');
    TimeTravel::to($this, '2026-11-09 10:05');
    $a = ToolMemories::customerSays($scene->company, BOUNDARY_PHONE, 'A kdy přijedete?');

    expect(ToolMemories::records($scene->company))->toHaveCount(1)
        ->and(ToolMemories::replayed($b))->toBeFalse()
        ->and(ToolMemories::replayed($a))->toBeTrue()
        ->and(ToolMemories::system($b))->not->toContain($scene->jobId)
        ->and($other->customerId)->not->toBe($scene->customerId);
});

it('dvě místnosti bez člověka (skryté číslo) si paměť nesdílí, každá vidí svou', function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    $hidden = fn (string $key, string $id, string $body) => Rooms::receive($scene->company, new IncomingMessage('sms', 'test', $id, $body, conversationKey: $key));
    ToolMemories::customerWrites($scene->company, $hidden('first', 'm1', 'Dobrý den, máte volno?'), $this->openJobs);
    TimeTravel::to($this, '2026-11-09 10:04');

    $second = ToolMemories::customerWrites($scene->company, $hidden('second', 'm2', 'Dobrý den, kolik to stojí?'));
    TimeTravel::to($this, '2026-11-09 10:05');
    $first = ToolMemories::customerWrites($scene->company, $hidden('first', 'm3', 'A zítra?'));

    expect(ToolMemories::replayed($second))->toBeFalse()
        ->and(ToolMemories::replayed($first))->toBeTrue();
});

it('v téže místnosti se přehraje jen výsledek pod týmž zákazníkem: jiný člověk ani tah bez člověka ne', function (string $whose, bool $replayed) {
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    $room = ReplyTurns::room($scene->company);
    $person = ['týž zákazník' => $scene->customerId, 'jiný zákazník' => $scene->otherCustomer('602111222')->customerId, 'bez člověka' => null][$whose];
    TimeTravel::to($this, '2026-11-09 10:01');
    boundaryEarlier($scene, $room, AssistantMode::Customer, $person, 'VYSLEDEK');
    TimeTravel::to($this, '2026-11-09 10:04');

    expect(str_contains(ToolMemories::system(ToolMemories::customerSays($scene->company, BOUNDARY_PHONE, 'A teď?')), 'VYSLEDEK'))->toBe($replayed);
})->with([
    'týž zákazník' => ['týž zákazník', true],
    'jiný zákazník' => ['jiný zákazník', false],
    'bez člověka' => ['bez člověka', false],
]);

it('místnost bez člověka nevidí výsledek pod zákazníkem, jen svůj bez člověka', function (bool $withPerson, bool $replayed) {
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    $received = Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'h1', 'Dobrý den.', conversationKey: 'hidden'));
    TimeTravel::to($this, '2026-11-09 10:01');
    boundaryEarlier($scene, (string) $received->roomId, AssistantMode::Customer, $withPerson ? $scene->customerId : null, 'VYSLEDEK');
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::customerWrites($scene->company, Rooms::receive($scene->company, new IncomingMessage('sms', 'test', 'h2', 'A teď?', conversationKey: 'hidden')));

    expect(str_contains(ToolMemories::system($model), 'VYSLEDEK'))->toBe($replayed);
})->with(['pod zákazníkem' => [true, false], 'bez člověka' => [false, true]]);

it('tah zákazníka nevidí výsledek řemeslníka ani Hlídače v téže místnosti', function (AssistantMode $mode) {
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    $room = ReplyTurns::room($scene->company);
    TimeTravel::to($this, '2026-11-09 10:01');
    boundaryEarlier($scene, $room, $mode, $scene->customerId, 'CIZI_REZIM');
    TimeTravel::to($this, '2026-11-09 10:04');

    expect(ToolMemories::system(ToolMemories::customerSays($scene->company, BOUNDARY_PHONE, 'A teď?')))->not->toContain('CIZI_REZIM');
})->with([AssistantMode::Tradesman, AssistantMode::Watcher, AssistantMode::Dictation]);

it('tah řemeslníka nevidí výsledek z rozhovoru se zákazníkem, ani zapsaný nad jeho rozhovorem', function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $scene = Appointments::scene(phone: BOUNDARY_PHONE);
    ToolMemories::customerSays($scene->company, BOUNDARY_PHONE, 'Jak to vypadá?', $this->openJobs);
    ToolMemories::recordedTurn($scene->company, AssistantMode::Customer, ConversationTurnSubject::NAME, $scene->workerId, null, 'list_open_jobs', 'ZAKAZNIK');
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::say($scene, 'Co mám zítra?');

    expect(ToolMemories::records($scene->company))->toHaveCount(2)
        ->and(ToolMemories::replayed($model))->toBeFalse();
});

it('vrácené přiřazení: v cílové místnosti nic z doby přiřazení ani před ním, vrácená místnost má svou paměť zpátky (#1719)', function () {
    // Hodiny databáze (`app_clock()`, čas přiřazení a vrácení) a čas tahů jdou spolu: bez cestování v čase.
    DatabaseClock::reset();
    // Jana a Petr (bez čísla) si píšou každý ve své místnosti, Petrova se pak omylem přiřadí Janě (scéna #692).
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->person = People::create($this->company, 'Jana', '+420731000111');
    $this->jana = Rooms::sms($this->company, '+420731000111', 'Zpráva Jany.');
    $this->petr = Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'));
    ToolMemories::customerWrites($this->company, $this->petr, $this->openJobs);
    RoomReturnScene::assign($this);
    // Petr píše dál v Janině místnosti: tah nad ní čte jeho zprávy pod Janou.
    ToolMemories::customerWrites($this->company, Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'later', 'Petr píše dál.', conversationKey: 'petr')), $this->openJobs);
    RoomReturnScene::undo($this);
    Turns::drainEvents();

    $jana = ToolMemories::customerSays($this->company, '+420731000111', 'Tady Jana, jak to vypadá?');
    $petr = ToolMemories::customerWrites($this->company, Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'again', 'Petr znovu.', conversationKey: 'petr')));
    // Tah založený ve stejné vteřině jako konec rezervy vrácení (#692), jen o zlomek dřív, se nepřehraje (hranice na
    // mikrosekundy); tah po rezervě ano.
    $last = (string) CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('room_id', $this->jana->roomId)->orderByDesc('id')->value('id'));
    $returned = (string) CompanyContext::run($this->company->id, fn () => Room::query()->whereKey($this->jana->roomId)->value('assignment_returned_at'));
    Turns::startAt(ReturnedAssignment::latestOvertaken(CarbonImmutable::parse($returned))->startOfSecond());
    ToolMemories::recordedTurn($this->company, AssistantMode::Customer, RoomTurnSubject::NAME, (string) $this->jana->roomId, $this->person, 'list_open_jobs', 'TESNE_PRED', lastInputId: $last);
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now()->addSeconds(5));
    ToolMemories::recordedTurn($this->company, AssistantMode::Customer, RoomTurnSubject::NAME, (string) $this->jana->roomId, $this->person, 'list_open_jobs', 'PO_VRACENI', lastInputId: $last);
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now()->addSeconds(10));
    $janaAgain = ToolMemories::customerSays($this->company, '+420731000111', 'A ještě?');

    expect(ToolMemories::records($this->company))->toHaveCount(4)
        ->and(ToolMemories::replayed($jana))->toBeFalse()
        ->and(substr_count(ToolMemories::system($petr), '] list_open_jobs'))->toBe(1)
        ->and(ToolMemories::system($janaAgain))->toContain('PO_VRACENI')->not->toContain('TESNE_PRED')
        ->and(substr_count(ToolMemories::system($janaAgain), '] list_open_jobs'))->toBe(1);
});
