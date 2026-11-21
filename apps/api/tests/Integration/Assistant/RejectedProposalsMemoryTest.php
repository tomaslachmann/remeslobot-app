<?php

use App\Domain\Assistant\Rejections\RememberRejectedKind;
use App\Domain\Company\Company;
use App\Domain\Memories\Memory;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Třikrát zahozený druh návrhu k zákazníkovi za sebou (#228): kód zapíše paměť `observed` „nenavrhovat“,
 * kdy a jak se Bára ozve, posuzuje model (eval, TODO(#746)). Šev 1: zápis paměti přes konzumenta logu.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Proposals::registerTestModules());

const REJECTION_REJECTION_OTHER_COMMAND = ['type' => 'test_rename_user', 'input' => ['name' => 'Jiný']];

/** Karta s příkazem `$command` v místnosti a rozhodnutí řemeslníka. */
function declineStreakDecide(Company $company, string $userId, string $room, string $decision, array $command = ['type' => 'test_command', 'input' => []]): void
{
    $card = Proposals::approval($company, $room, $command);
    Proposals::answer($company, $userId, $card, ['decision' => $decision]);
    Turns::drainEvents();
}

/** @return list<Memory> */
function observedRejectionMemories(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Memory::query()->where('origin', 'observed')->get()->all());
}

it('po třetím zamítnutí téhož druhu zapíše paměť, že ho nenavrhovat', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $room = Proposals::room($company);

    declineStreakDecide($company, $user, $room, 'decline');
    declineStreakDecide($company, $user, $room, 'decline');
    expect(observedRejectionMemories($company))->toBe([]);

    declineStreakDecide($company, $user, $room, 'decline');

    $memories = observedRejectionMemories($company);
    expect($memories)->toHaveCount(1)
        ->and($memories[0]->person_id)->toBe(CompanyContext::run($company->id, fn () => RoomCustomer::of($room)))
        ->and($memories[0]->text)->toBe(RememberRejectedKind::text('test_command'));
});

it('čtvrté zamítnutí paměť nezdvojí', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $room = Proposals::room($company);

    foreach (range(1, 4) as $_) {
        declineStreakDecide($company, $user, $room, 'decline');
    }

    expect(observedRejectionMemories($company))->toHaveCount(1);
});

it('schválení řadu přeruší', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $room = Proposals::room($company);

    declineStreakDecide($company, $user, $room, 'decline');
    declineStreakDecide($company, $user, $room, 'decline');
    declineStreakDecide($company, $user, $room, 'approve');
    declineStreakDecide($company, $user, $room, 'decline');

    expect(observedRejectionMemories($company))->toBe([]);
});

it('zamítnutí jiného druhu řadu nepřeruší ani nepočítá', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $room = Proposals::room($company);

    declineStreakDecide($company, $user, $room, 'decline');
    declineStreakDecide($company, $user, $room, 'decline', REJECTION_REJECTION_OTHER_COMMAND);
    declineStreakDecide($company, $user, $room, 'decline');
    expect(observedRejectionMemories($company))->toBe([]);

    declineStreakDecide($company, $user, $room, 'decline');
    expect(observedRejectionMemories($company))->toHaveCount(1);
});

it('řadu počítá zvlášť pro každého zákazníka', function () {
    $company = Companies::create('Truhlářství Novák');
    $user = Proposals::tradesman($company);
    $first = Proposals::room($company, '+420777123456');
    $second = Proposals::room($company, '+420777654321');

    declineStreakDecide($company, $user, $first, 'decline');
    declineStreakDecide($company, $user, $second, 'decline');
    declineStreakDecide($company, $user, $first, 'decline');
    declineStreakDecide($company, $user, $second, 'decline');

    expect(observedRejectionMemories($company))->toBe([]);
});
