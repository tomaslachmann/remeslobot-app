<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\DatabaseClock;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Paměť nástrojů jde za místností (#1719, rozhodnutí zakladatele 1. 12. 2026: po sloučení lidí a přiřazení místnosti
 * se přenese). Řádky tabulky chování: přiřazení místnosti z neznámého čísla, sloučení dvou lidí, vrácení přiřazení
 * a nic cizího (jiný zákazník, jiná firma, jiný režim). Záznamy dřívějších tahů zakládá {@see ToolMemories::recordedTurn()}
 * přímo v databázi se značkou ve výsledku; tah, který je čte, běží celý se slepým fakem. Hodiny databáze (čas přiřazení
 * a vrácení) a čas tahů jdou spolu: bez cestování v čase, jako u vrácení v `CustomerToolMemoryBoundaryTest`.
 */

uses(CleanDatabase::class);

const FOLLOWS_JANA = '+420731000111';
const FOLLOWS_KAREL = '+420731000333';

beforeEach(function () {
    DatabaseClock::reset();
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    [$this->company, $this->otherCompany] = Companies::two();
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    // Jana a Karel jsou zákazníci s vlastní místností, Petr píše ze skrytého čísla (místnost bez člověka).
    $this->person = People::create($this->company, 'Jana', FOLLOWS_JANA);
    $this->jana = Rooms::sms($this->company, FOLLOWS_JANA, 'Zpráva Jany.');
    $this->karel = People::create($this->company, 'Karel', FOLLOWS_KAREL);
    Rooms::sms($this->company, FOLLOWS_KAREL, 'Zpráva Karla.');
    $this->petr = Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'));
    // Záznam `$marker` z dřívějšího tahu režimu `$mode` nad místností `$room` pod zákazníkem `$person`.
    $this->remember = function (string $room, ?string $person, string $marker, AssistantMode $mode = AssistantMode::Customer): void {
        $first = (string) CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where(fn ($messages) => $messages->where('room_id', $room)->orWhere('origin_room_id', $room))->orderBy('id')->value('id'));
        ToolMemories::recordedTurn($this->company, $mode, RoomTurnSubject::NAME, $room, $person, 'list_open_jobs', $marker, lastInputId: $first);
        Turns::repairInserts();
    };
    ($this->remember)((string) $this->petr->roomId, null, 'PETR_PRED');
    ($this->remember)((string) $this->jana->roomId, $this->person, 'JANA_PRED');
});

afterEach(fn () => Turns::repairInserts());

/** Systém tahu zákazníka, který napíše z čísla `$phone`. */
function followsSays(mixed $test, string $phone, string $said = 'Jak to vypadá?'): string
{
    return ToolMemories::system(ToolMemories::customerSays($test->company, $phone, $said));
}

it('místnost z neznámého čísla se přiřadí zákazníkovi: Bára v další zprávě zná výsledky z ní i své', function () {
    // Pojistka: záznam bez zákazníka se přehraje jen z anonymní místnosti, ne z místnosti s člověkem.
    ($this->remember)((string) $this->jana->roomId, null, 'BEZ_ZAKAZNIKA');
    RoomReturnScene::assign($this);

    expect(followsSays($this, FOLLOWS_JANA))->toContain('PETR_PRED')->toContain('JANA_PRED')->not->toContain('BEZ_ZAKAZNIKA');
});

it('dva lidé se sloučí: paměť obou místností je u výsledného člověka, i když píše z čísla sloučeného', function () {
    $pavel = People::create($this->company, 'Pavel', '+420731000222');
    $room = (string) Rooms::sms($this->company, '+420731000222', 'Zpráva Pavla.')->roomId;
    ($this->remember)($room, $pavel, 'PAVEL_PRED');
    People::merge($this->company, $pavel, $this->person);

    expect(followsSays($this, FOLLOWS_JANA))->toContain('PAVEL_PRED')->toContain('JANA_PRED')
        ->and(followsSays($this, '+420731000222', 'Tady zase Pavel.'))->toContain('PAVEL_PRED')->toContain('JANA_PRED');
});

it('sloučení přes dva kroky: paměť člověka sloučeného do sloučeného vede až k výslednému', function () {
    $pavel = People::create($this->company, 'Pavel', '+420731000222');
    ($this->remember)((string) Rooms::sms($this->company, '+420731000222', 'Zpráva Pavla.')->roomId, $pavel, 'PAVEL_PRED');
    $eva = People::create($this->company, 'Eva', '+420731000444');
    ($this->remember)((string) Rooms::sms($this->company, '+420731000444', 'Zpráva Evy.')->roomId, $eva, 'EVA_PRED');
    People::merge($this->company, $pavel, $eva);
    People::merge($this->company, $eva, $this->person);

    expect(followsSays($this, FOLLOWS_JANA))->toContain('PAVEL_PRED')->toContain('EVA_PRED')->toContain('JANA_PRED');
});

it('nic cizího: jiný zákazník, jiná firma ani jiný režim z přiřazené místnosti', function () {
    ($this->remember)((string) $this->petr->roomId, null, 'HLIDAC', AssistantMode::Watcher);
    RoomReturnScene::assign($this);
    People::create($this->otherCompany, 'Jana', FOLLOWS_JANA);
    $otherCompany = ToolMemories::system(ToolMemories::customerSays($this->otherCompany, FOLLOWS_JANA, 'Jak to vypadá?'));

    expect(followsSays($this, FOLLOWS_KAREL))->not->toContain('PETR_PRED')->not->toContain('JANA_PRED')
        ->and($otherCompany)->not->toContain('PETR_PRED')->not->toContain('JANA_PRED')
        ->and(followsSays($this, FOLLOWS_JANA))->toContain('PETR_PRED')->not->toContain('HLIDAC');
});

it('omylem přiřazená místnost se vrátí: u Jany z ní nic nezůstane, Petr má svou paměť zpátky, smíšené tahy nikde', function () {
    RoomReturnScene::assign($this);
    // Doba omylu: Jana zná i volání z Petrovy místnosti, stejně jako jeho zprávy v historii.
    expect(followsSays($this, FOLLOWS_JANA))->toContain('PETR_PRED')->toContain('JANA_PRED');
    ($this->remember)((string) $this->jana->roomId, $this->person, 'SMISENE');
    RoomReturnScene::undo($this);
    Turns::drainEvents();

    $petr = ToolMemories::system(ToolMemories::customerWrites($this->company, Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'again', 'Petr znovu.', conversationKey: 'petr'))));

    // Známý okraj (rozhodnutí orchestrátora 2. 12. 2026): Jana po vrácení zapomene i vlastní paměť z doby před omylem.
    expect(followsSays($this, FOLLOWS_JANA))->not->toContain('PETR_PRED')->not->toContain('SMISENE')->not->toContain('JANA_PRED')
        ->and($petr)->toContain('PETR_PRED')->not->toContain('SMISENE')->not->toContain('JANA_PRED');
});

it('vrácení a pak sloučení cílového člověka do třetího: u výsledného nic z doby omylu (review #1728 B1)', function () {
    RoomReturnScene::assign($this);
    ($this->remember)((string) $this->jana->roomId, $this->person, 'SMISENE_U_JANY');
    RoomReturnScene::undo($this);
    Turns::drainEvents();
    $dana = People::create($this->company, 'Dana', '+420731000555');
    ($this->remember)((string) Rooms::sms($this->company, '+420731000555', 'Zpráva Dany.')->roomId, $dana, 'DANA');
    People::merge($this->company, $this->person, $dana);

    expect(followsSays($this, '+420731000555'))->not->toContain('SMISENE_U_JANY')->not->toContain('PETR_PRED')
        ->and(followsSays($this, FOLLOWS_JANA, 'Tady Jana.'))->not->toContain('SMISENE_U_JANY')->not->toContain('PETR_PRED');
});

it('vrácení po prvním sloučení a pak další sloučení: u výsledného nic z doby omylu (review #1728 B1)', function () {
    $dana = People::create($this->company, 'Dana', '+420731000555');
    $danaRoom = (string) Rooms::sms($this->company, '+420731000555', 'Zpráva Dany.')->roomId;
    People::merge($this->company, $this->person, $dana);
    expect(CompanyActions::run($this->company, new AssignRoom($this->petr->roomId, $dana))->ok())->toBeTrue();
    ($this->remember)($danaRoom, $dana, 'SMISENE_U_DANY');
    RoomReturnScene::undo($this);
    Turns::drainEvents();
    $eva = People::create($this->company, 'Eva', '+420731000666');
    Rooms::sms($this->company, '+420731000666', 'Zpráva Evy.');
    People::merge($this->company, $dana, $eva);

    expect(followsSays($this, '+420731000666'))->not->toContain('SMISENE_U_DANY')->not->toContain('PETR_PRED')
        ->and(followsSays($this, FOLLOWS_JANA, 'Tady Jana.'))->not->toContain('SMISENE_U_DANY')->not->toContain('PETR_PRED');
});

it('dvě vrácení v jednom rozhovoru: po sloučení platí řez podle pozdějšího z nich (review #1728 S1)', function () {
    RoomReturnScene::assign($this);
    RoomReturnScene::undo($this);
    Turns::drainEvents();
    // Smíšený záznam Dany vznikne až po rezervě prvního vrácení (u Jany), aby ho řez podle dřívějšího vrácení pustil.
    sleep(2);
    $dana = People::create($this->company, 'Dana', '+420731000555');
    $danaRoom = (string) Rooms::sms($this->company, '+420731000555', 'Zpráva Dany.')->roomId;
    ($this->remember)($danaRoom, $dana, 'DANA_PRED');
    $olga = (string) Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'olga', 'Dotaz Olgy.', conversationKey: 'olga'))->roomId;
    expect(CompanyActions::run($this->company, new AssignRoom($olga, $dana))->ok())->toBeTrue();
    ($this->remember)($danaRoom, $dana, 'SMISENE_DANA');
    expect(CompanyActions::run($this->company, new UnassignRoom($olga), (string) Str::uuid7(), Actor::tradesman($this->company->id, $this->owner->id))->ok())->toBeTrue();
    Turns::drainEvents();
    People::merge($this->company, $this->person, $dana);

    expect(followsSays($this, '+420731000555'))->not->toContain('SMISENE_DANA')->not->toContain('DANA_PRED')->not->toContain('JANA_PRED');
});

it('vrácená místnost přiřazená dalšímu člověku nepřinese záznam z doby u předchozího', function () {
    RoomReturnScene::assign($this);
    // Tah nad původním ID místnosti v době přiřazení běží pod zákazníkem cíle.
    ($this->remember)((string) $this->petr->roomId, $this->person, 'U_JANY');
    RoomReturnScene::undo($this);
    Turns::drainEvents();
    expect(CompanyActions::run($this->company, new AssignRoom($this->petr->roomId, $this->karel))->ok())->toBeTrue();

    expect(followsSays($this, FOLLOWS_KAREL))->toContain('PETR_PRED')->not->toContain('U_JANY')->not->toContain('JANA_PRED');
});

it('výmaz po přiřazení smaže i paměť přiřazené místnosti', function () {
    RoomReturnScene::assign($this);
    app(ToolMemoryErasure::class)->company($this->company->id);

    expect(ToolMemories::records($this->company))->toBe([])
        ->and(ToolMemories::replayed(ToolMemories::customerSays($this->company, FOLLOWS_JANA, 'Jak to vypadá?')))->toBeFalse();
});
