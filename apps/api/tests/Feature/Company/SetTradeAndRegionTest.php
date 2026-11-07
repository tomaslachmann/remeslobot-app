<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Users\Actions\RenameUser;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;

/*
 * Zápis oboru a regionu firmy a jména řemeslníka (#571) přes `Actions::run`: autorizace, izolace
 * firem, verze, délka a znak NUL. Co z toho model vidí, ověřuje `TradesmanProfileContextTest`.
 */

function tradeOwner(Company $company): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user);

    return Actor::tradesman($company->id, $user->id);
}

/** @return array{?string, ?string, int} */
function tradeStored(Company $company): array
{
    return CompanyContext::run($company->id, function () {
        $current = Company::current();

        return [$current->trade, $current->region, $current->version];
    });
}

function tradeEvents(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'company.trade_and_region_changed')->count());
}

it('vlastník zapíše obor a region, verze povyšuje a událost nese jen verzi', function () {
    [$company] = Companies::two();

    $result = app(Actions::class)->run(tradeOwner($company), new SetTradeAndRegion('podlahy', 'Praha a Střední Čechy', 1));

    expect($result->ok())->toBeTrue()
        ->and($result->data['version'])->toBe(2)
        ->and(tradeStored($company))->toBe(['podlahy', 'Praha a Střední Čechy', 2])
        ->and(CompanyContext::run($company->id, fn () => json_decode((string) DB::table('domain_events')->where('type', 'company.trade_and_region_changed')->value('payload'), true)))->toBe(['version' => 2]);
});

it('stejné údaje nezmění verzi ani nezapíšou další událost a zastaralou verzi odmítne jako konflikt', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $owner = tradeOwner($company);
    $actions->run($owner, new SetTradeAndRegion('podlahy', null, 1));

    expect($actions->run($owner, new SetTradeAndRegion(' podlahy ', null, 2))->data['version'])->toBe(2)
        ->and(tradeEvents($company))->toBe(1)
        ->and($actions->run($owner, new SetTradeAndRegion('obklady', null, 1))->outcome)->toBe(Outcome::Conflict)
        ->and(tradeStored($company))->toBe(['podlahy', null, 2]);
});

it('prázdný text údaj smaže a víc řádků uloží jako jeden', function (string $blank) {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $owner = tradeOwner($company);
    $actions->run($owner, new SetTradeAndRegion('podlahy', "Praha\n\nBrno", 1));

    expect(tradeStored($company))->toBe(['podlahy', 'Praha Brno', 2]);

    $actions->run($owner, new SetTradeAndRegion($blank, null, 2));

    expect(tradeStored($company))->toBe([null, null, 3]);
})->with(['prázdný řetězec' => [''], 'jen mezery a odřádkování' => [" \n\t "]]);

it('obor a region změní jen aktivní vlastník dané firmy; parťák v rozhovoru se zákazníkem nikdy', function () {
    [$company, $other] = Companies::two();
    $actions = app(Actions::class);
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $pending = Companies::user();
    $actions->run(Actor::system($company->id), new AddMember($pending->id, 'owner'));
    $outside = Companies::user();
    Companies::addMember($other, $outside);
    $set = new SetTradeAndRegion('podlahy', 'Praha', 1);

    expect($actions->run(Actor::tradesman($company->id, $member->id), $set)->data['code'])->toBe('owner_required')
        ->and($actions->run(Actor::tradesman($company->id, $pending->id), $set)->data['code'])->toBe('owner_required')
        ->and($actions->run(Actor::tradesman($company->id, $outside->id), $set)->data['code'])->toBe('owner_required')
        ->and($actions->run(Actor::assistant($company->id), $set)->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and($actions->run(Actor::assistantFor($company->id, (string) Str::uuid7()), $set)->data['code'] ?? null)->toBe('not_a_member')
        ->and(fn () => $actions->run(Actor::system($company->id), $set))->toThrow(LogicException::class, 'uživatelského aktéra')
        ->and(tradeStored($company))->toBe([null, null, 1]);
});

it('zápis jedné firmy se druhé nedotkne a číst jde jen ve vlastním kontextu', function () {
    [$company, $other] = Companies::two();

    app(Actions::class)->run(tradeOwner($company), new SetTradeAndRegion('podlahy', 'Praha', 1));

    expect(tradeStored($other))->toBe([null, null, 1])
        ->and(CompanyContext::run($other->id, fn () => Company::query()->whereKey($company->id)->value('trade')))->toBeNull();
});

it('příliš dlouhý údaj odmítne a nezapíše; znak NUL odmítne dřív, než akce začne', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $owner = tradeOwner($company);
    $long = str_repeat('ž', TradesmanProfile::MAX_LENGTH + 1);

    expect($actions->run($owner, new SetTradeAndRegion($long, null, 1))->data['code'])->toBe('profile_value_too_long')
        ->and($actions->run($owner, new SetTradeAndRegion(null, $long, 1))->data['code'])->toBe('profile_value_too_long')
        ->and($actions->run($owner, new SetTradeAndRegion("pod\0lahy", null, 1))->outcome)->toBe(Outcome::Rejected)
        ->and($actions->run($owner, new SetTradeAndRegion(null, "Pra\0ha", 1))->outcome)->toBe(Outcome::Rejected)
        ->and(tradeStored($company))->toBe([null, null, 1]);

    expect($actions->run($owner, new SetTradeAndRegion(str_repeat('ž', TradesmanProfile::MAX_LENGTH), null, 1))->ok())->toBeTrue();
});

it('jméno řemeslníka změní akce jen jemu; příliš dlouhé a se znakem NUL odmítne', function () {
    $user = Companies::user();
    $other = Companies::user();
    $actions = app(Actions::class);
    $name = fn (string $id) => UserContext::run($id, fn () => DB::table('users')->where('id', $id)->value('name'));
    $otherName = $name($other->id);

    expect($actions->run(Actor::user($user->id), new RenameUser('Josef Novák'))->ok())->toBeTrue()
        ->and($name($user->id))->toBe('Josef Novák')
        ->and($name($other->id))->toBe($otherName)
        ->and($actions->run(Actor::user($user->id), new RenameUser(str_repeat('ž', RenameUser::MAX_LENGTH + 1)))->data['code'])->toBe('name_too_long')
        ->and($actions->run(Actor::user($user->id), new RenameUser("Jo\0sef"))->outcome)->toBe(Outcome::Rejected)
        ->and($name($user->id))->toBe('Josef Novák');
});
