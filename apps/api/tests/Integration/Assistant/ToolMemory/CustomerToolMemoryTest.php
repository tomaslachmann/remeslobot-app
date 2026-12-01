<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\SubjectLock;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Queue\Jobs\FakeJob;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Paměť nástrojů v rozhovoru se zákazníkem (#1662): scény přes dvě zprávy odvozeným fakem (id bere z bloku paměti
 * v promptu), okno 4 zpráv a 72 hodin, stropy 6 000 / 3 000 a zámek subjektu. Rozhodnutí zakladatele 27. 11. 2026:
 * „Ano, s menším stropem (Doporučeno)“ (původně 3 000 / 1 500 znaků; #1715 je podle měření velikostí výsledků zvedl na 6 000 / 3 000,
 * protože týden oken s dojezdem má kolem 1 900 znaků). „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16 (`Appointments`).
 * Hranice mezi zákazníky a režimy jsou v `CustomerToolMemoryBoundaryTest`.
 */

uses(CleanDatabase::class);

const CUSTOMER_MEMORY_PHONE = '777123456';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = Appointments::scene(phone: CUSTOMER_MEMORY_PHONE);
    Turns::drainEvents();
    // Výpis volných oken na středu a čtvrtek, pak text: tah skončí zálohou předání.
    $this->slots = fn (string $said = 'Kdy byste mohli přijít na zaměření?') => ToolMemories::customerSays(
        $this->scene->company, CUSTOMER_MEMORY_PHONE, $said,
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
    );
});

afterEach(fn () => Turns::repairInserts());

/** Okna z výsledku `list_free_slots` v bloku paměti promptu. */
function customerMemoryWindows(Prompt $prompt): array
{
    return json_decode(ToolMemories::remembered($prompt, FreeSlotsTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['windows'];
}

it('volné okno, pak „ve středu v 10?“: tvrzení free_window s oknem z bloku, bez nového výpisu', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: FreeWindowClaim::class);
    ($this->slots)();
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'A šlo by to ve středu v 10?',
        fn (Prompt $prompt) => ReplyTurns::call('Ano, {claim:1}.', [['kind' => 'free_window', 'window_id' => customerMemoryWindows($prompt)[0]['id'], 'starts_at' => ['2026-11-11T10:00:00+01:00']]]),
        ReplyTurns::checkPasses(),
    );
    $room = ReplyTurns::room($this->scene->company);

    expect(ToolMemories::system($model))->toContain(ToolMemoryBlock::HEADER."\n[pondělí 9. 11. v 10:00] list_free_slots {")
        ->and(array_column(ToolMemories::records($this->scene->company), 'tool_name'))->toBe([FreeSlotsTool::NAME])
        ->and(array_column(Turns::outbound($this->scene->company, $room), 'body'))->toContain('Ano, ve středu 11. listopadu v 10:00.');
});

it('nabídka míst, pak „ta druhá“: save_job_address s place_id a job_id z bloku, bez nového hledání', function () {
    $offered = [new AddressCandidate('ChIJplaceKolinDlouha12abc', 'Dlouhá 12, 280 02 Kolín, Česko'), new AddressCandidate('ChIJplaceKutnaHoraDlouha12x', 'Dlouhá 12, 284 01 Kutná Hora, Česko')];
    app(FakeGeocoding::class)->offer('Dlouhá 12', ...$offered);
    ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'Bydlím v Dlouhé 12.', Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => 'Dlouhá 12'], id: 'call_address'));
    TimeTravel::to($this, '2026-11-09 10:04');

    ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'Ta druhá.', function (Prompt $prompt) {
        $result = ToolMemories::remembered($prompt, SaveJobAddressTool::NAME)['result'];
        preg_match_all('~\(place_id ([^)]+)\)~', $result, $places);
        preg_match('~job_id ([0-9a-f-]{36})~', $result, $job);

        return Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => $places[1][1], 'job_id' => $job[1]], id: 'call_confirm');
    });

    expect(Jobs::load($this->scene->company, $this->scene->jobId)->site()?->placeId)->toBe('ChIJplaceKutnaHoraDlouha12x')
        ->and(app(FakeGeocoding::class)->queries())->toBe(['Dlouhá 12']);
});

it('přehrává se jen z posledních 4 zpráv a nejvýš 72 hodin starý výsledek', function (int $between, string $later, bool $replayed) {
    ($this->slots)();
    for ($i = 1; $i <= $between; $i++) {
        TimeTravel::to($this, sprintf('2026-11-09 11:%02d', $i));
        ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, "Zpráva {$i}.");
    }
    TimeTravel::to($this, $later);

    expect(ToolMemories::replayed(ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'A teď?')))->toBe($replayed);
})->with([
    'výpis je čtvrtá zpráva zpět' => [3, '2026-11-09 12:00', true],
    'výpis je pátá zpráva zpět' => [4, '2026-11-09 12:00', false],
    'po 72 hodinách' => [0, '2026-11-12 10:00', true],
    'po 72 hodinách a minutě' => [0, '2026-11-12 10:01', false],
]);

it('blok nepřekročí 6 000 znaků a výsledek nad 3 000 znaků je značka', function (int $chars, bool $full) {
    $room = ReplyTurns::room($this->scene->company);
    // Dva dřívější pokusy o první zprávu scény (kurzor vstupů zůstane na ní).
    $first = (string) CompanyContext::run($this->scene->company->id, fn () => RoomMessage::query()->where('room_id', $room)->value('id'));
    TimeTravel::to($this, '2026-11-09 09:00');
    ToolMemories::recordedTurn($this->scene->company, AssistantMode::Customer, RoomTurnSubject::NAME, $room, $this->scene->customerId, 'get_job_details', str_repeat('ř', 3000), lastInputId: $first);
    TimeTravel::to($this, '2026-11-09 09:01');
    ToolMemories::recordedTurn($this->scene->company, AssistantMode::Customer, RoomTurnSubject::NAME, $room, $this->scene->customerId, 'list_open_jobs', str_repeat('ž', $chars), lastInputId: $first);
    TimeTravel::to($this, '2026-11-09 10:00');

    $system = ToolMemories::system(ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'A teď?'));
    $block = substr($system, (int) strpos($system, ToolMemoryBlock::HEADER));

    expect(mb_strlen($block))->toBeLessThanOrEqual(6000)
        ->and(str_contains($block, str_repeat('ž', $chars)))->toBe($full)
        ->and(str_contains($block, "list_open_jobs {}\n→ ".ToolMemoryBlock::MARKER))->toBe(! $full)
        // Dva výsledky po 3 000 znacích se do 6 000 nevejdou: starší zůstane jen jako značka; vedle značky se vejde.
        ->and(str_contains($block, str_repeat('ř', 3000)))->toBe(! $full)
        ->and(str_contains($block, "get_job_details {}\n→ ".ToolMemoryBlock::MARKER))->toBe($full);
})->with(['3 000 znaků' => [3000, true], '3 001 znaků' => [3001, false]]);

it('zámek subjektu: druhý job nad místností nezačne, dokud první tah paměť nedopsal, pak ji dostane', function () {
    $run = function (): RunAssistantTurn {
        $job = new RunAssistantTurn($this->scene->company->id, RoomTurnSubject::NAME, ReplyTurns::room($this->scene->company), AssistantMode::Customer);
        $job->setJob(new FakeJob);
        (new SubjectLock($job->companyId, $job->subjectType, $job->subjectId))->handle($job, fn (RunAssistantTurn $job) => $job->handle(app(AssistantTurns::class)));

        return $job;
    };
    $during = null;
    // První tah jde jobem pod zámkem; po výsledku výpisu (záznam paměti je zapsaný) se o tah pokusí druhý job.
    Rooms::sms($this->scene->company, CUSTOMER_MEMORY_PHONE, 'Kdy můžete?');
    FakeModel::swap([
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
        function () use ($run, &$during): Reply {
            $during = $run();

            return Reply::withText('Předám to.');
        },
        ReplyTurns::forcedFails(),
    ]);
    $run()->assertNotReleased();
    Turns::drainEvents();
    $during?->assertReleased(SubjectLock::WAIT);
    $turnsAfterFirst = count(Turns::all($this->scene->company));
    TimeTravel::to($this, '2026-11-09 10:04');

    expect($during)->not->toBeNull()
        ->and($turnsAfterFirst)->toBe(1)
        ->and(ToolMemories::replayed(ToolMemories::customerSays($this->scene->company, CUSTOMER_MEMORY_PHONE, 'A ve středu?')))->toBeTrue();
});
