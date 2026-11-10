<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Drawer\Sections\Days\Days;
use App\Domain\Events\EventConsumers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Šev 1 (#290): kroky v detailu dne jsou ty, které vznikly při návrzích v rozhovoru řemeslníka. Návrh
 * se vyřídí skutečně přes exekutora a odkaz do rozhovoru zapíše skutečný konzument `ProposalEntries`
 * (karta z tahu pro zákazníka má po vyřízení výsledek v rozhovoru toho, kdo ji vyřídil). Konzumenti
 * vidí jen commitnuté události, proto čistá databáze.
 */
uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    drawerDaysDrain();
});

function drawerDaysDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Karta z tahu pro zákazníka nad novou místností; vrátí její ID. */
function drawerDaysCard(Appointments $scene): string
{
    $room = Proposals::room($scene->company);
    $turn = Turns::finished($scene->company, AssistantMode::Customer, $room);
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', ['text' => 'Poslat odpověď?', 'command' => ['type' => 'test_command', 'input' => []]], $room, subjectType: 'room', turnId: $turn)));
    drawerDaysDrain();

    return $card;
}

function drawerDaysDecide(Appointments $scene, string $card, string $userId): void
{
    Proposals::answer($scene->company, $userId, $card, ['decision' => 'approve']);
    drawerDaysDrain();
}

/** Druhy kroků v detailu dne `$date` pro čtenáře `$userId`. @return list<string> */
function drawerDaysSteps(Appointments $scene, string $userId, string $date): array
{
    $detail = CompanyContext::run($scene->company->id, fn () => UserContext::run($userId, fn () => app(Days::class)->detail(LocalDate::fromString($date), Actor::tradesman($scene->company->id, $userId))));

    return array_map(fn ($step) => $step->kind->value, $detail->steps);
}

it('kroky karty, kterou čtenář vyřídil, jsou v detailu dne; kroky návrhu bez místa v jeho rozhovoru ne', function () {
    drawerDaysDecide($this->scene, drawerDaysCard($this->scene), $this->scene->workerId);
    $room = Proposals::room($this->scene->company, '+420777000999');
    Proposals::answer($this->scene->company, $this->scene->workerId, Proposals::approval($this->scene->company, $room), ['decision' => 'approve']);
    drawerDaysDrain();

    expect(drawerDaysSteps($this->scene, $this->scene->workerId, '2026-11-09'))->toBe(['proposed', 'did']);
});

it('kroky karty jsou v dni, kdy se zapsaly, i když ji čtenář vyřídil až o dva dny později', function () {
    $card = drawerDaysCard($this->scene);
    $this->travel(2)->days();
    drawerDaysDecide($this->scene, $card, $this->scene->workerId);

    expect(drawerDaysSteps($this->scene, $this->scene->workerId, '2026-11-09'))->toBe(['proposed'])
        ->and(drawerDaysSteps($this->scene, $this->scene->workerId, '2026-11-11'))->toBe(['did']);
});

it('kolega ve firmě kroky karty z cizího rozhovoru nevidí', function () {
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    drawerDaysDecide($this->scene, drawerDaysCard($this->scene), $this->scene->workerId);

    expect(drawerDaysSteps($this->scene, $this->scene->workerId, '2026-11-09'))->toBe(['proposed', 'did'])
        ->and(drawerDaysSteps($this->scene, $colleague->id, '2026-11-09'))->toBe([]);
});
