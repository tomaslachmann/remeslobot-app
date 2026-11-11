<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\CompanyRoles;
use App\Domain\Company\MembershipRole;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CheckConstraints;
use Tests\Support\Companies;
use Tests\Support\Proposals;

it('role členství v kódu a CHECK v databázi mají stejné hodnoty', function () {
    expect(CheckConstraints::values('memberships_role_check'))->toEqualCanonicalizing(array_column(MembershipRole::cases(), 'value'));
});

it('jako vlastník jedná jen vlastník za firmu, sám nebo přes parťáka; účet, člen ani parťák sám za sebe ne', function () {
    $firm = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($firm);
    $member = Companies::user();
    Companies::addMember($firm, $member, 'member');
    $acts = fn (Actor $actor): bool => CompanyContext::run($firm->id, fn () => CompanyRoles::ownerActs($actor));

    expect($acts(Actor::tradesman($firm->id, $owner)))->toBeTrue()
        ->and($acts(Actor::assistantFor($firm->id, $owner)))->toBeTrue()
        // Účet vlastníka mimo firmu za firmu nejedná, i když ID patří vlastníkovi.
        ->and($acts(Actor::user($owner)))->toBeFalse()
        ->and($acts(Actor::tradesman($firm->id, $member->id)))->toBeFalse()
        ->and($acts(Actor::assistant($firm->id)))->toBeFalse();
});
