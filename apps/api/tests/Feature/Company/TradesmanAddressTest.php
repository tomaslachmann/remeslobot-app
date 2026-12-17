<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Company;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Membership;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Oslovení člena (#1646) přes `Actions::run`: výchozí tykání, člen ho nastaví jen sobě, verze a událost bez hodnoty,
 * oslovení jiného člena se nemění a persona firmy čte oslovení vlastníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | nový člen | tykání |
 * | člen si nastaví vykání | uloženo, verze povýšena, událost nese jen verzi |
 * | totéž oslovení znovu; mezitím jiná změna členství (místo) | beze změny; oslovení se zapíše, bez konfliktu |
 * | jiný člen firmy | jeho oslovení beze změny |
 * | neaktivní člen, zákazník | odmítnuto |
 */

function addressMember(Company $company, string $role = 'member'): Actor
{
    $user = Companies::user();
    Companies::addMember($company, $user, $role);

    return Actor::tradesman($company->id, $user->id);
}

/** @return array{TradesmanAddress, int} oslovení a verze členství aktéra */
function addressStored(Actor $member): array
{
    return CompanyContext::run((string) $member->companyId, function () use ($member) {
        $membership = Membership::activeFor((string) $member->id);

        return [$membership->address_form, $membership->version];
    });
}

it('člen má výchozí tykání, vykání si nastaví sám a událost nese jen verzi', function () {
    [$company] = Companies::two();
    $member = addressMember($company);
    $colleague = addressMember($company);

    $result = app(Actions::class)->run($member, new SetTradesmanAddress(TradesmanAddress::Formal));

    expect(addressStored($colleague))->toBe([TradesmanAddress::Informal, 1])
        ->and($result->data)->toBe(['version' => 2])
        ->and(addressStored($member))->toBe([TradesmanAddress::Formal, 2])
        ->and(array_column(CompanyActions::events($company, 'member.address_changed'), 'payload'))->toBe([['version' => 2]]);
});

it('stejné oslovení verzi nemění a oslovení nenese očekávanou verzi: kartu po jiné změně členství nic neshodí', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $member = addressMember($company);
    $actions->run($member, new SetTradesmanAddress(TradesmanAddress::Formal));

    expect($actions->run($member, new SetTradesmanAddress(TradesmanAddress::Formal))->data['version'])->toBe(2)
        ->and(array_column(CompanyActions::events($company, 'member.address_changed'), 'payload'))->toHaveCount(1);

    // Výchozí místo posune verzi téhož členství; oslovení se přesto zapíše (žádný falešný konflikt).
    expect($actions->run($member, new SetHomeBase(new HomeBase('Dílna, Polní 3, Olomouc'), 2))->ok())->toBeTrue()
        ->and($actions->run($member, new SetTradesmanAddress(TradesmanAddress::Informal))->data['version'])->toBe(4)
        ->and(addressStored($member))->toBe([TradesmanAddress::Informal, 4]);
});

it('oslovení nastaví jen aktivní člen sám sobě; zákazník nikdy', function () {
    [$company] = Companies::two();
    $actions = app(Actions::class);
    $pending = Companies::user();
    $actions->run(Actor::system($company->id), new AddMember($pending->id, 'member'));
    $set = new SetTradesmanAddress(TradesmanAddress::Formal);

    expect($actions->run(Actor::tradesman($company->id, $pending->id), $set)->data['code'])->toBe('member_not_active')
        ->and($actions->run(Actor::assistant($company->id), $set)->data['code'] ?? null)->toBe('forbidden_for_customer');
});

it('persona firmy oslovuje podle vlastníka, ostatní členové ji nemění', function () {
    [$company] = Companies::two();
    $owner = addressMember($company, 'owner');
    $member = addressMember($company);
    $personas = app(CompanyAssistantPersonas::class);

    app(Actions::class)->run($member, new SetTradesmanAddress(TradesmanAddress::Formal));
    expect($personas->of($company->id)->tradesmanAddress)->toBe(TradesmanAddress::Informal);

    app(Actions::class)->run($owner, new SetTradesmanAddress(TradesmanAddress::Formal));
    expect($personas->of($company->id)->tradesmanAddress)->toBe(TradesmanAddress::Formal);
});

it('oslovení člena jedné firmy persona jiné firmy nevidí', function () {
    [$company, $other] = Companies::two();
    $owner = addressMember($company, 'owner');
    addressMember($other, 'owner');
    app(Actions::class)->run($owner, new SetTradesmanAddress(TradesmanAddress::Formal));
    $personas = app(CompanyAssistantPersonas::class);

    expect($personas->of($company->id)->tradesmanAddress)->toBe(TradesmanAddress::Formal)
        ->and($personas->of($other->id)->tradesmanAddress)->toBe(TradesmanAddress::Informal);
});
