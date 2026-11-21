<?php

use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\Memory;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Třikrát zahozený druh návrhu k zákazníkovi za sebou (#228): kód zapíše paměť `observed` „nenavrhovat“ jako
 * příprava složky před probuzením myslícího tahu (pořadí: `CuePreparationsTest`); kdy a jak se Bára ozve, posuzuje model (eval, TODO(#746)).
 * Šev 1: zápis paměti přes konzumenty logu událostí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    Proposals::registerTestModules();
    // Kurzory konzumentů od `Now` vzniknou při prvním běhu: bez něj by dávka zamítnutí před prvním během zůstala bez povšimnutí.
    app(EventConsumers::class)->run();
});

const REJECTION_OTHER_COMMAND = ['type' => 'test_rename_user', 'input' => ['name' => 'Jiný']];

const REJECTION_TEXT = 'Nenavrhovat testovací příkaz: řemeslník u tohoto zákazníka třikrát za sebou zahodil takový návrh.';

/**
 * Řemeslník rozhodne o nové kartě s příkazem `$command`; události zůstanou nezpracované.
 *
 * @param  array<string, mixed>  $command
 */
function rejectionAnswer(Company $company, string $userId, string $room, string $decision, array $command = ['type' => 'test_command', 'input' => []], string $subjectType = 'room'): string
{
    // Každá karta má vlastní text: stejný obsah čekajícího návrhu by se sloučil s předchozí kartou.
    static $number = 0;
    $card = Proposals::id(Proposals::raise($company, 'approval', ['text' => 'Poslat Novákovi odpověď č. '.++$number.'?', 'command' => $command], $room, subjectType: $subjectType));
    Proposals::answer($company, $userId, $card, ['decision' => $decision]);

    return $card;
}

/** @param  array<string, mixed>  $command */
function rejectionDecide(Company $company, string $userId, string $room, string $decision, array $command = ['type' => 'test_command', 'input' => []]): string
{
    $card = rejectionAnswer($company, $userId, $room, $decision, $command);
    Turns::drainEvents();

    return $card;
}

/** @return list<Memory> */
function rejectionMemories(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Memory::query()->where('origin', 'observed')->orderBy('id')->get()->all());
}

/** Stav návrhů a událostí vyřízení pro hlášku selhání. */
function rejectionDebug(Company $company): string
{
    return CompanyContext::run($company->id, fn () => (string) json_encode([
        'proposals' => Proposal::query()->orderBy('created_at')->get(['id', 'status', 'outcome', 'settled_at'])->toArray(),
        'memories' => Memory::query()->count(),
        'remember_invocations' => DB::table('action_invocations')->where('command_type', RememberMemory::class)->get(['outcome', 'reason'])->toArray(),
        'blocked' => app(EventConsumers::class)->blockedInCurrentCompany(),
    ], JSON_UNESCAPED_UNICODE));
}

/** @return array{Company, string, string} */
function rejectionScene(): array
{
    $company = Companies::create('Truhlářství Novák');

    return [$company, Proposals::tradesman($company), Proposals::room($company)];
}

it('po třetím zamítnutí téhož druhu zapíše paměť s českým popisem druhu', function () {
    [$company, $user, $room] = rejectionScene();

    rejectionDecide($company, $user, $room, 'decline');
    rejectionDecide($company, $user, $room, 'decline');
    expect(rejectionMemories($company))->toBe([]);

    rejectionDecide($company, $user, $room, 'decline');

    $memories = rejectionMemories($company);
    expect($memories)->toHaveCount(1)
        ->and($memories[0]->person_id)->toBe(CompanyContext::run($company->id, fn () => RoomCustomer::of($room)))
        ->and($memories[0]->text)->toBe(REJECTION_TEXT)->toBe(RememberRejectedKind::text('testovací příkaz'));
});

it('čtvrté zamítnutí platnou paměť nezdvojí', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 4) as $_) {
        rejectionDecide($company, $user, $room, 'decline');
    }

    expect(rejectionMemories($company))->toHaveCount(1);
});

it('víc zamítnutí zpracovaných v jedné dávce zapíše jednu paměť', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 4) as $_) {
        rejectionAnswer($company, $user, $room, 'decline');
    }
    Turns::drainEvents();

    expect(rejectionMemories($company))->toHaveCount(1, rejectionDebug($company));
});

it('třetí zamítnutí zapíše paměť, i když řemeslník mezitím schválil další návrh', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 3) as $_) {
        rejectionAnswer($company, $user, $room, 'decline');
    }
    rejectionAnswer($company, $user, $room, 'approve');
    Turns::drainEvents();

    expect(rejectionMemories($company))->toHaveCount(1, rejectionDebug($company));
});

it('schválení řadu přeruší', function () {
    [$company, $user, $room] = rejectionScene();

    rejectionDecide($company, $user, $room, 'decline');
    rejectionDecide($company, $user, $room, 'decline');
    rejectionDecide($company, $user, $room, 'approve');
    rejectionDecide($company, $user, $room, 'decline');

    expect(rejectionMemories($company))->toBe([]);
});

it('zamítnutí jiného druhu řadu nepřeruší ani nepočítá', function () {
    [$company, $user, $room] = rejectionScene();

    rejectionDecide($company, $user, $room, 'decline');
    rejectionDecide($company, $user, $room, 'decline', REJECTION_OTHER_COMMAND);
    rejectionDecide($company, $user, $room, 'decline');
    expect(rejectionMemories($company))->toBe([]);

    rejectionDecide($company, $user, $room, 'decline');
    expect(rejectionMemories($company))->toHaveCount(1);
});

it('stažený ani neprovedený návrh řadu nemění', function () {
    [$company, $user, $room] = rejectionScene();

    rejectionDecide($company, $user, $room, 'decline');
    Proposals::cancelledByTradesman($company, $room);
    rejectionDecide($company, $user, $room, 'approve', ['type' => 'test_command', 'input' => ['fail' => true]]);
    Turns::drainEvents();
    rejectionDecide($company, $user, $room, 'decline');
    expect(rejectionMemories($company))->toBe([]);

    rejectionDecide($company, $user, $room, 'decline');
    expect(rejectionMemories($company))->toHaveCount(1);
});

it('zapomenutou paměť další zamítnutí zapíše znovu', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 3) as $_) {
        rejectionDecide($company, $user, $room, 'decline');
    }
    Memories::forget($company, rejectionMemories($company)[0]->id);
    expect(CompanyContext::run($company->id, fn () => Memory::query()->whereNull('forgotten_at')->count()))->toBe(0);

    rejectionDecide($company, $user, $room, 'decline');

    expect(CompanyContext::run($company->id, fn () => Memory::query()->whereNull('forgotten_at')->where('origin', 'observed')->count()))->toBe(1);
});

it('opakované zpracování téže události paměť nezdvojí', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 3) as $_) {
        $card = rejectionDecide($company, $user, $room, 'decline');
    }
    CompanyContext::run($company->id, function () use ($card) {
        $event = app(EventLog::class)->latest(ProposalSettled::class, $card) ?? throw new LogicException('Událost vyřízení chybí.');
        app(RememberRejectedKind::class)->prepare($event);
        app(RememberRejectedKind::class)->prepare($event);
    });

    expect(rejectionMemories($company))->toHaveCount(1);
});

it('řadu počítá zvlášť pro každého zákazníka', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $first = Proposals::room($company, '+420777123456');
    $second = Proposals::room($company, '+420777654321');

    rejectionDecide($company, $user, $first, 'decline');
    rejectionDecide($company, $user, $second, 'decline');
    rejectionDecide($company, $user, $first, 'decline');
    rejectionDecide($company, $user, $second, 'decline');

    expect(rejectionMemories($company))->toBe([]);
});

it('subjekt bez zákazníka paměť nezapíše', function () {
    [$company, $user] = rejectionScene();

    foreach (range(1, 3) as $_) {
        rejectionAnswer($company, $user, (string) Str::uuid7(), 'decline', subjectType: 'test_subject');
        Turns::drainEvents();
    }

    expect(rejectionMemories($company))->toBe([]);
});

it('spojené místnosti téhož člověka se počítají dohromady', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $person = People::create($company, 'Jana', '+420731000111');
    $jana = (string) Rooms::sms($company, '+420731000111', 'Zpráva Jany.')->roomId;
    $petr = (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'První dotaz Petra.', conversationKey: 'petr'))->roomId;
    expect(CompanyActions::run($company, new AssignRoom($petr, $person))->ok())->toBeTrue();

    rejectionDecide($company, $user, $jana, 'decline');
    rejectionDecide($company, $user, $jana, 'decline');
    rejectionDecide($company, $user, $petr, 'decline');

    expect(rejectionMemories($company))->toHaveCount(1);
});

it('zamítnutí ve firmě A nezapíše paměť ve firmě B', function () {
    [$company, $user, $room] = rejectionScene();
    $other = Companies::create('Instalatér Dvořák');
    Proposals::room($other);

    foreach (range(1, 3) as $_) {
        rejectionDecide($company, $user, $room, 'decline');
    }

    expect(rejectionMemories($company))->toHaveCount(1)->and(rejectionMemories($other))->toBe([]);
});

it('druh bez popisu paměť nezaloží a nic nespadne', function () {
    [$company, $user, $room] = rejectionScene();

    foreach (range(1, 3) as $_) {
        rejectionDecide($company, $user, $room, 'decline', ['type' => 'test_money', 'input' => []]);
    }

    expect(rejectionMemories($company))->toBe([], rejectionDebug($company));
});

it('řada se počítá přes zamítnutí jiného druhu mezi nimi (A B A B A)', function () {
    [$company, $user, $room] = rejectionScene();

    foreach ([null, REJECTION_OTHER_COMMAND, null, REJECTION_OTHER_COMMAND, null] as $command) {
        rejectionDecide($company, $user, $room, 'decline', $command ?? ['type' => 'test_command', 'input' => []]);
    }

    expect(rejectionMemories($company))->toHaveCount(1);
});

it('návrh bez události vyřízení se do řady nepočítá', function () {
    [$company, $user, $room] = rejectionScene();

    rejectionDecide($company, $user, $room, 'decline');
    // Vyřízený řádek, ke kterému událost `proposal.settled` v logu není: do řady nepatří.
    $orphan = Proposals::id(Proposals::raise($company, 'approval', ['text' => 'Osiřelá karta?', 'command' => ['type' => 'test_command', 'input' => []]], $room));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $orphan)->update(['outcome' => 'declined', 'settled_at' => now(), 'status' => 'answered', 'answer' => json_encode(['decision' => 'decline']), 'answered_by' => $user, 'answered_at' => now()]);
    rejectionDecide($company, $user, $room, 'decline');

    expect(rejectionMemories($company))->toBe([]);
});
