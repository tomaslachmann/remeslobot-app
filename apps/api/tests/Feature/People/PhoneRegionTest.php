<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Company\Actions\SetPhoneRegion;
use App\Domain\Company\Company;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\Channels\Sms\SmsChannel;
use App\Domain\Rooms\Senders\SenderIdentification;
use App\Domain\Rooms\Senders\SenderKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\People;

function phoneRegionOwner(Company $company): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user);

    return Actor::tradesman($company->id, $user->id);
}

it('normalizuje podle nastavení každé firmy a mezinárodní čísla zachovává', function () {
    [$cz, $sk] = Companies::two();
    expect(app(Actions::class)->run(phoneRegionOwner($sk), new SetPhoneRegion('SK', 1))->ok())->toBeTrue();
    $types = app(IdentifierTypes::class);
    $identify = fn ($company, $number) => CompanyContext::run($company->id, fn () => $types->identify('phone', $number)->value);

    expect($identify($cz, '905 123 456'))->toBe('+420905123456')
        ->and($identify($sk, '0905 123 456'))->toBe('+421905123456')
        ->and($identify($cz, '+421 905 123 456'))->toBe('+421905123456')
        ->and($identify($sk, '+420 777 123 456'))->toBe('+420777123456')
        ->and($identify($cz, '777 123 456'))->toBe('+420777123456');
});

it('příchozí zprávu spáruje podle regionu její firmy', function () {
    [$cz, $sk] = Companies::two();
    app(Actions::class)->run(phoneRegionOwner($sk), new SetPhoneRegion('SK', 1));
    $person = People::create($sk, 'Jana', '+421905123456');
    $sender = app(SenderIdentification::class)->identify($sk->id, new SmsChannel, '0905 123 456', null);

    expect($sender->kind)->toBe(SenderKind::Known)->and($sender->personId)->toBe($person)
        ->and(app(SenderIdentification::class)->identify($cz->id, new SmsChannel, '0905 123 456', null)->personId)->toBeNull();
});

it('neplatný region odmítne a zastaralou verzi nezapíše', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $actor = phoneRegionOwner($company);
    $invalid = $actions->run($actor, new SetPhoneRegion('XX', 1));
    expect($invalid->data['code'])->toBe('invalid_phone_region')
        ->and($invalid->reason)->toBe('Neplatný telefonní region; použij podporovaný kód velkými písmeny.')
        ->and($actions->run($actor, new SetPhoneRegion('SK', 1))->ok())->toBeTrue()
        ->and($actions->run($actor, new SetPhoneRegion('CZ', 1))->outcome)->toBe(Outcome::Conflict)
        ->and(CompanyContext::run($company->id, fn () => app(IdentifierTypes::class)->identify('phone', '0905123456')->value))->toBe('+421905123456');
});

it('uloží a najde slovenské národní číslo přes veřejné akce', function () {
    [$company] = Companies::two();
    app(Actions::class)->run(phoneRegionOwner($company), new SetPhoneRegion('SK', 1));
    $person = People::create($company, 'Jana', '0905 123 456');

    expect(People::load($company, $person)['identifiers'])->toBe(['phone:+421905123456'])
        ->and(People::messageFrom($company, '+421905123456'))->toBe($person);
});

it('stejný region nezmění verzi ani nevytvoří další událost', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $actor = phoneRegionOwner($company);
    $changed = $actions->run($actor, new SetPhoneRegion('SK', 1));
    $same = $actions->run($actor, new SetPhoneRegion('SK', 2));
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');

    expect($changed->data['version'])->toBe(2)->and($same->data['version'])->toBe(2)
        ->and(CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'company.phone_region_changed')->count()))->toBe(1)
        // Parťák v rozhovoru se zákazníkem nastavení firmy nemění: třída rizika ho odmítne (#212).
        ->and($actions->run(Actor::assistant($company->id), new SetPhoneRegion('CZ', 2))->data['code'] ?? null)->toBe('forbidden_for_customer')
        // Parťák jedná jen za aktivního člena firmy; za člena smí jen to, co člen (vlastník mění region).
        ->and($actions->run(Actor::assistantFor($company->id, (string) Str::uuid7()), new SetPhoneRegion('CZ', 2))->data['code'] ?? null)->toBe('not_a_member')
        ->and($actions->run(Actor::assistantFor($company->id, $member->id), new SetPhoneRegion('CZ', 2))->data['code'] ?? null)->toBe('owner_required');
});

it('normalizace telefonu vyžaduje aktivní kontext firmy', function () {
    [$company] = Companies::two();
    $types = app(IdentifierTypes::class);
    expect(fn () => $types->identify('phone', '777123456'))->toThrow(LogicException::class, 'CompanyContext::run()')
        ->and(fn () => CompanyContext::actingFor($company->id, fn () => $types->identify('phone', '777123456')))->toThrow(LogicException::class, 'CompanyContext::run()');
});

it('při změně regionu se uložené číslo nepřepíše a číslo s jinou předvolbou se nespáruje', function () {
    [$company] = Companies::two();
    $person = People::create($company, 'Jana', '905 123 456');
    app(Actions::class)->run(phoneRegionOwner($company), new SetPhoneRegion('SK', 1));
    $sender = app(SenderIdentification::class)->identify($company->id, new SmsChannel, '+421905123456', null);

    expect(People::load($company, $person)['identifiers'])->toBe(['phone:+420905123456'])
        ->and($sender->kind)->toBe(SenderKind::New)
        ->and($sender->identifier->value)->toBe('+421905123456');
});

it('region změní jen aktivní vlastník dané firmy', function () {
    [$company, $other] = Companies::two();
    $owner = phoneRegionOwner($company);
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $outside = Companies::user();
    Companies::addMember($other, $outside, 'owner');
    $actions = app(Actions::class);
    $pending = Companies::user();
    $actions->run(Actor::system($company->id), new AddMember($pending->id, 'owner'));

    expect($actions->run(Actor::tradesman($company->id, $pending->id), new SetPhoneRegion('SK', 1))->data['code'])->toBe('owner_required')
        ->and($actions->run(Actor::tradesman($company->id, $member->id), new SetPhoneRegion('SK', 1))->data['code'])->toBe('owner_required')
        ->and($actions->run(Actor::tradesman($company->id, $outside->id), new SetPhoneRegion('SK', 1))->data['code'])->toBe('owner_required')
        ->and(fn () => $actions->run(Actor::system($company->id), new SetPhoneRegion('SK', 1)))->toThrow(LogicException::class, 'uživatelského aktéra')
        ->and($actions->run($owner, new SetPhoneRegion('SK', 1))->ok())->toBeTrue();
});

it('firma může při založení zvolit region pro národní čísla', function () {
    $companyId = (string) Str::uuid7();
    $result = app(Actions::class)->run(Actor::system($companyId), new CreateCompany('slovak-company', 'Slovenská firma', 'SK'));
    $identifier = CompanyContext::run($companyId, fn () => app(IdentifierTypes::class)->identify('phone', '0905123456'));

    expect($result->ok())->toBeTrue()->and($identifier->value)->toBe('+421905123456')
        ->and(app(Actions::class)->run(Actor::system($invalid = (string) Str::uuid7()), new CreateCompany('invalid-company', 'Firma', 'XX'))->data['code'])->toBe('invalid_phone_region')
        ->and(CompanyContext::run($invalid, fn () => DB::table('action_invocations')->count()))->toBe(0);
});
