<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\Company;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\HomeBase\MemberHomeBases;
use App\Domain\Company\Membership;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Location\GeoPoint;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Výchozí místo člena firmy (#819) přes `Actions::run`: člen ho nastaví jen sám sobě, verze,
 * událost bez adresy, izolace firem a poloha z geocodingu mimo transakci. Že ho nevidí zákazník
 * v tahu Báry, ověřuje `HomeBaseCustomerTest`.
 */

const HOME_ADDRESS = 'Zahradní 77, Horní Lhota';

function homeMember(Company $company, string $role = 'member'): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user, $role);

    return Actor::tradesman($company->id, $user->id);
}

function homeOwnPoint(string $address = HOME_ADDRESS): HomeBase
{
    return new HomeBase($address, point: new GeoPoint(49.5938, 17.2509));
}

/** @return array{?HomeBase, ?int} výchozí místo a verze členství aktéra */
function homeStored(Actor $member): array
{
    return CompanyContext::run((string) $member->companyId, function () use ($member) {
        $membership = Membership::activeFor((string) $member->id);

        return [$membership?->homeBase(), $membership?->version];
    });
}

/** @return list<array<string, mixed>> obsahy událostí o změně výchozího místa */
function homeEvents(Company $company): array
{
    return array_column(CompanyActions::events($company, 'member.home_base_changed'), 'payload');
}

it('člen si zapíše výchozí místo s polohou, verze členství povyšuje a událost nese jen verzi', function () {
    [$company] = Companies::two();
    $member = homeMember($company);

    $result = app(Actions::class)->run($member, new SetHomeBase(homeOwnPoint(" Zahradní 77,\nHorní Lhota "), 1));

    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['version' => 2, 'located' => true])
        ->and(homeStored($member))->toEqual([homeOwnPoint(), 2])
        ->and(homeEvents($company))->toBe([['version' => 2]])
        ->and(app(MemberHomeBases::class)->location($company->id, homeOwnPoint()))->toEqual(new GeoPoint(49.5938, 17.2509));
});

it('stejné místo nezmění verzi ani nezapíše další událost a zastaralou verzi odmítne jako konflikt', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $member = homeMember($company);
    $actions->run($member, new SetHomeBase(homeOwnPoint(), 1));

    expect($actions->run($member, new SetHomeBase(homeOwnPoint(), 2))->data['version'])->toBe(2)
        ->and(homeEvents($company))->toHaveCount(1)
        ->and($actions->run($member, new SetHomeBase(new HomeBase('Dílna, Polní 3, Olomouc'), 1))->outcome)->toBe(Outcome::Conflict)
        ->and(homeStored($member))->toEqual([homeOwnPoint(), 2]);

    // Nové místo staré celé nahradí, i když polohu nemá.
    expect($actions->run($member, new SetHomeBase(new HomeBase('Dílna, Polní 3, Olomouc'), 2))->data)->toEqual(['version' => 3, 'located' => false])
        ->and(homeStored($member))->toEqual([new HomeBase('Dílna, Polní 3, Olomouc'), 3]);
});

it('místo bez adresy, s příliš dlouhou adresou nebo s neplatnou polohou odmítne a nezapíše', function (HomeBase $invalid) {
    [$company] = Companies::two();
    $member = homeMember($company);

    expect(app(Actions::class)->run($member, new SetHomeBase($invalid, 1))->data['code'])->toBe('invalid_home_base')
        ->and(homeStored($member))->toBe([null, 1])
        ->and(homeEvents($company))->toBe([]);
})->with([
    'prázdná adresa' => [new HomeBase(" \n\t ")],
    'příliš dlouhá adresa' => [new HomeBase(str_repeat('ž', HomeBase::MAX_ADDRESS_LENGTH + 1))],
    'odkaz na místo i vlastní souřadnice' => [new HomeBase(HOME_ADDRESS, 'place-1', new GeoPoint(49.5938, 17.2509))],
    'prázdný odkaz na místo' => [new HomeBase(HOME_ADDRESS, '')],
    'odkaz na místo jen z mezer' => [new HomeBase(HOME_ADDRESS, " \n ")],
    'příliš dlouhý odkaz na místo' => [new HomeBase(HOME_ADDRESS, str_repeat('a', HomeBase::MAX_PLACE_ID_LENGTH + 1))],
    'šířka mimo rozsah' => [new HomeBase(HOME_ADDRESS, point: new GeoPoint(90.5, 17.2509))],
    'délka mimo rozsah' => [new HomeBase(HOME_ADDRESS, point: new GeoPoint(49.5938, -180.5))],
]);

it('výchozí místo nastaví jen aktivní člen sám sobě; parťák v rozhovoru se zákazníkem nikdy', function () {
    [$company, $other] = Companies::two();
    $actions = app(Actions::class);
    $member = homeMember($company);
    $colleague = homeMember($company, 'owner');
    $pending = Companies::user();
    $actions->run(Actor::system($company->id), new AddMember($pending->id, 'member'));
    $outside = homeMember($other);
    $set = new SetHomeBase(homeOwnPoint(), 1);

    expect($actions->run(Actor::tradesman($company->id, $pending->id), $set)->data['code'])->toBe('member_not_active')
        ->and($actions->run(Actor::tradesman($company->id, (string) $outside->id), $set)->data['code'])->toBe('member_not_active')
        ->and($actions->run(Actor::assistant($company->id), $set)->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(fn () => $actions->run(Actor::system($company->id), $set))->toThrow(LogicException::class, 'uživatelského aktéra')
        ->and($actions->run($member, $set)->ok())->toBeTrue()
        ->and(homeStored($member))->toEqual([homeOwnPoint(), 2])
        ->and(homeStored($colleague))->toBe([null, 1])
        ->and(homeStored($outside))->toBe([null, 1]);
});

it('místo člena jedné firmy druhá firma nevidí a číst jde jen ve vlastním kontextu', function () {
    [$company, $other] = Companies::two();
    $member = homeMember($company);
    homeMember($other);
    app(Actions::class)->run($member, new SetHomeBase(homeOwnPoint(), 1));

    $seenFromOther = CompanyContext::run($other->id, fn () => [
        Membership::activeFor((string) $member->id),
        DB::table('memberships')->whereNotNull('home_base_address')->count(),
        DB::table('domain_events')->where('type', 'member.home_base_changed')->count(),
    ]);

    expect($seenFromOther)->toBe([null, 0, 0]);
});

it('potvrzený návrh geocodingu uloží jako odkaz na místo bez souřadnic a polohu vrátí geocoding', function () {
    [$company] = Companies::two();
    $member = homeMember($company);
    app(FakeGeocoding::class)->add(new GeocodedPlace('place-1', 'Zahradní 77, 783 01 Horní Lhota, Česko', 'Zahradní 77', 'Horní Lhota', '783 01', 'Olomoucký kraj', 'CZ', new GeoPoint(49.5938, 17.2509)));
    $homeBases = app(MemberHomeBases::class);

    $result = $homeBases->confirm($member, HOME_ADDRESS, 'place-1', 1, 'home-base-1');

    [$stored] = homeStored($member);
    expect($result->data)->toEqual(['version' => 2, 'located' => true, 'unlocated_reason' => null])
        ->and($stored)->toEqual(new HomeBase(HOME_ADDRESS, 'place-1'))
        ->and($homeBases->location($company->id, $stored))->toEqual(new GeoPoint(49.5938, 17.2509));

    // Opakování téhož požadavku se geocodingu neptá a nic nezapíše; vrátí jen uložený výsledek akce.
    app(FakeGeocoding::class)->unavailable();
    expect($homeBases->confirm($member, HOME_ADDRESS, 'place-1', 1, 'home-base-1')->data)->toEqual(['version' => 2, 'located' => true])
        ->and(homeStored($member))->toEqual([new HomeBase(HOME_ADDRESS, 'place-1'), 2])
        ->and($homeBases->location($company->id, $stored))->toBeNull();
});

it('když geocoding neodpoví nebo místo nezná, zůstane adresa bez polohy a výsledek říká proč', function (bool $down, string $reason) {
    [$company] = Companies::two();
    $member = homeMember($company);
    app(FakeGeocoding::class)->unavailable($down);

    $result = app(MemberHomeBases::class)->confirm($member, HOME_ADDRESS, 'neznamy-navrh', 1);

    expect($result->data)->toEqual(['version' => 2, 'located' => false, 'unlocated_reason' => $reason])
        ->and(homeStored($member))->toEqual([new HomeBase(HOME_ADDRESS), 2])
        ->and(app(MemberHomeBases::class)->location($company->id, new HomeBase(HOME_ADDRESS)))->toBeNull();
})->with(['výpadek' => [true, 'unavailable'], 'neznámé místo' => [false, 'not_found']]);

it('adresa bez návrhu geocodingu se uloží bez polohy a bez důvodu, odkaz na místo se uloží očištěný', function () {
    [$company] = Companies::two();
    $member = homeMember($company);
    app(FakeGeocoding::class)->add(new GeocodedPlace('place-1', 'Zahradní 77, 783 01 Horní Lhota, Česko', 'Zahradní 77', 'Horní Lhota', '783 01', 'Olomoucký kraj', 'CZ', new GeoPoint(49.5938, 17.2509)));
    $homeBases = app(MemberHomeBases::class);

    expect($homeBases->confirm($member, HOME_ADDRESS, null, 1)->data)->toEqual(['version' => 2, 'located' => false, 'unlocated_reason' => null])
        ->and($homeBases->confirm($member, HOME_ADDRESS, " place-1\n", 2)->data)->toEqual(['version' => 3, 'located' => true, 'unlocated_reason' => null])
        ->and(homeStored($member))->toEqual([new HomeBase(HOME_ADDRESS, 'place-1'), 3]);
});

it('ověření adresy ani čtení polohy v otevřené transakci neproběhne, geocoding volá síť', function () {
    [$company] = Companies::two();
    $member = homeMember($company);
    $homeBases = app(MemberHomeBases::class);

    expect(fn () => DB::transaction(fn () => $homeBases->confirm($member, HOME_ADDRESS, 'place-1', 1)))
        ->toThrow(LogicException::class, 'MemberHomeBases::confirm volá síť (geocoding), nesmí běžet v otevřené transakci.')
        ->and(fn () => DB::transaction(fn () => $homeBases->location($company->id, new HomeBase(HOME_ADDRESS, 'place-1'))))
        ->toThrow(LogicException::class, 'MemberHomeBases::location volá síť (geocoding), nesmí běžet v otevřené transakci.')
        ->and(homeStored($member))->toBe([null, 1]);
});

it('výchozí místo není v převodu členství na pole, ve stručném popisu firmy pro Báru ani na výloze', function () {
    [$company] = Companies::two();
    $owner = homeMember($company, 'owner');
    app(Actions::class)->run($owner, new SetHomeBase(homeOwnPoint(), 1));

    $serialized = CompanyContext::run($company->id, fn () => json_encode(Membership::activeFor((string) $owner->id), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    $brief = CompanyContext::run($company->id, fn () => app(TurnContext::class)->companyBrief(Company::current()));

    expect($serialized)->not->toContain('Zahradní')->not->toContain('home_base')->not->toContain('49.5938')
        ->and($brief)->not->toContain('Zahradní')->not->toContain('Horní Lhota');
    $this->get('/'.$company->slug)->assertOk()->assertDontSee('Zahradní')->assertDontSee('Horní Lhota')->assertDontSee('49.5938');
});
