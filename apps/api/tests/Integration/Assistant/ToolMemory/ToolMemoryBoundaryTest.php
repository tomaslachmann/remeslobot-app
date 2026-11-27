<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Rooms\Room;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Rooms;

/*
 * Hranice paměti nástrojů (#1660): okno posledních 6 zpráv a 72 hodin, rozhovor, režim, firma. Okno počítá tahy,
 * které začala zpráva člověka; tahy z podnětu ho neukrajují a pokusy o tutéž zprávu jsou jedna zpráva.
 * Dřívější tahy jiného rozhovoru, režimu nebo podnětu zakládá {@see ToolMemories::earlierTurn()} přímo v databázi.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 10:00');
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    // Výpis kalendáře v 10:00, první tah rozhovoru.
    $this->listed = fn () => ToolMemories::say($this->scene, 'Co mám?', ToolMemories::listing());
    // `$count` dřívějších tahů od 10:01 po minutě, každý s jedním záznamem `$result`.
    $this->earlier = function (int $count, Appointments $scene, string $mode, string $trigger, ?string $lastInput, string $result): void {
        for ($i = 1; $i <= $count; $i++) {
            TimeTravel::to($this, sprintf('2026-11-09 10:%02d', $i));
            ToolMemories::earlierTurn($scene, $mode, $trigger, $lastInput ?? ($trigger === 'event' ? null : (string) Str::uuid7()), 'get_person_contact', "{$result} {$i}");
        }
    };
});

afterEach(fn () => Turns::repairInserts());

it('přehrává se jen z posledních 6 zpráv a nejvýš 72 hodin starý výsledek', function (int $between, string $later, bool $replayed) {
    ($this->listed)();
    for ($i = 1; $i <= $between; $i++) {
        TimeTravel::to($this, sprintf('2026-11-09 11:%02d', $i));
        ToolMemories::say($this->scene, "Zpráva {$i}.");
    }

    TimeTravel::to($this, $later);

    expect(ToolMemories::replayed(ToolMemories::say($this->scene, 'A teď?')))->toBe($replayed);
})->with([
    'výpis je šestá zpráva zpět' => [5, '2026-11-09 12:00', true],
    'výpis je sedmá zpráva zpět' => [6, '2026-11-09 12:00', false],
    'po 72 hodinách' => [0, '2026-11-12 10:00', true],
    'po 72 hodinách a minutě' => [0, '2026-11-12 10:01', false],
]);

it('jiný rozhovor téže firmy: výsledek druhého člena se nepřehraje a jeho tahy okno neukrojí', function () {
    ($this->listed)();
    $member = Companies::user();
    Companies::addMember($this->scene->company, $member);
    $colleague = new Appointments($this->scene->company, $member->id, $this->scene->customerId, $this->scene->jobId);
    ($this->earlier)(6, $colleague, 'tradesman', 'message', null, 'KOLEGA');

    TimeTravel::to($this, '2026-11-09 10:10');
    $system = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));

    expect($system)->toContain('] list_calendar_entries {')
        ->and($system)->not->toContain('KOLEGA');
});

it('jiný režim nad týmž rozhovorem: jeho výsledek se nepřehraje a jeho tahy okno neukrojí', function () {
    ($this->listed)();
    ($this->earlier)(6, $this->scene, 'dictation', 'message', null, 'DIKTAT');

    TimeTravel::to($this, '2026-11-09 10:10');
    $system = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));

    expect($system)->toContain('] list_calendar_entries {')
        ->and($system)->not->toContain('DIKTAT');
});

it('tahy z podnětu okno neukrojí, ale jejich výsledek se přehraje', function () {
    ($this->listed)();
    ($this->earlier)(6, $this->scene, 'tradesman', 'event', null, 'PODNET');
    for ($i = 1; $i <= 5; $i++) {
        TimeTravel::to($this, sprintf('2026-11-09 11:%02d', $i));
        ToolMemories::say($this->scene, "Zpráva {$i}.");
    }

    TimeTravel::to($this, '2026-11-09 12:00');
    $system = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));

    expect($system)->toContain('] list_calendar_entries {')
        ->and(substr_count($system, 'PODNET'))->toBe(6);
});

it('pokusy o tutéž zprávu (padlý a znovu otevřený tah) jsou v okně jedna zpráva', function () {
    ($this->listed)();
    // Zpráva v 10:01: její první tah padne (model nemá odpověď), pak ji odpovídají tři další pokusy.
    TimeTravel::to($this, '2026-11-09 10:01');
    $message = (string) Str::uuid7();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'A zítra?'], entryId: $message);
    Turns::drainEvents();
    ($this->earlier)(3, $this->scene, 'tradesman', 'message', $message, 'POKUS');
    for ($i = 1; $i <= 4; $i++) {
        TimeTravel::to($this, sprintf('2026-11-09 11:%02d', $i));
        ToolMemories::say($this->scene, "Zpráva {$i}.");
    }

    TimeTravel::to($this, '2026-11-09 12:00');
    $sixth = ToolMemories::system(ToolMemories::say($this->scene, 'A teď?'));
    TimeTravel::to($this, '2026-11-09 12:01');

    expect($sixth)->toContain('] list_calendar_entries {')
        ->and(ToolMemories::system(ToolMemories::say($this->scene, 'A ještě?')))->not->toContain('] list_calendar_entries {');
});

it('tah režimu bez zásady paměti nic nezapíše a blok nedostane (zákazník do #1662, Hlídač, hledání v šuplíku)', function () {
    Rooms::sms($this->scene->company, '777123456', 'Máte příští týden čas?');
    $room = (string) CompanyContext::run($this->scene->company->id, fn () => Room::query()->where('person_id', $this->scene->customerId)->value('id'));
    $ask = fn (): FakeModel => FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-10', 'to' => '2026-11-13'], id: 'call_slots'),
        Reply::withText('Předám to.'),
        ReplyTurns::forcedFails(),
    ]);
    $first = $ask();
    Turns::run($this->scene->company, $room);
    TimeTravel::to($this, '2026-11-09 10:04');
    Rooms::sms($this->scene->company, '777123456', 'A ve středu?');
    $second = $ask();
    Turns::run($this->scene->company, $room);

    expect(ReplyTurns::results($first))->not->toBe([])
        ->and(ToolMemories::records($this->scene->company))->toBe([])
        ->and(ToolMemories::replayed($second))->toBeFalse();
});

it('cizí firma paměť nevidí (RLS)', function () {
    ($this->listed)();
    $other = Appointments::scene(phone: '602999888');

    expect(ToolMemories::records($this->scene->company))->toHaveCount(1)
        ->and(CompanyContext::run($other->company->id, fn () => ToolRecord::query()->count()))->toBe(0);
});
