<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\VratData;
use Tests\Support\Firmy;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GiveDiscount;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;

/*
 * Strop verdiktu (#344) přes šev `Actions::run`: akce parťáka přísnější, než brána pustila, se
 * odmítne a nic se neprovede; bez stropu (parťák mimo bránu) se akce chová jako dřív; schválený
 * odložený příkaz a šablona režimu strop nastaví výslovně. Rozsah zákazníka na skutečných
 * termínech hlídá `CustomerConversationGrantTest`.
 */

beforeEach(function () {
    RiskActions::$executed = [];
});

/** Parťák v rozhovoru se zákazníkem firmy (nejedná za uživatele). */
function ceilingAssistant(?VerdictCeiling $ceiling): Actor
{
    [$a] = Firmy::dve();

    return Actor::assistant($a->id)->under($ceiling);
}

it('akce parťáka přísnější než strop verdiktu brány se odmítne a nic se neprovede', function (Verdict $gate, bool $granted) {
    GrantedAreas::install($granted);
    $actor = ceilingAssistant(VerdictCeiling::gate($gate, null));

    $result = app(Actions::class)->run($actor, new CommitToCustomer, 'test:ceiling');

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data)->toMatchArray(['code' => VerdictCeiling::ABOVE_CEILING, 'risk_class' => 'confirm_until_granted', 'ceiling' => 'execute'])
        ->and(RiskActions::$executed)->toBe([])
        ->and(CompanyContext::run((string) $actor->companyId, fn () => DB::table('action_invocations')->where('command_type', CommitToCustomer::class)->pluck('outcome')->all()))->toBe(['rejected']);
})->with([
    // Nástroj tvrdil volný typ, ale provedl závazek.
    'brána: proveď, bez povolení' => [Verdict::Execute, false],
    'brána: proveď, s povolením' => [Verdict::Execute, true],
    // Navrhni nic neprovádí: návrh čeká na řemeslníka.
    'brána: navrhni' => [Verdict::Propose, false],
    'brána: odmítni' => [Verdict::Reject, true],
]);

it('akce do stropu verdiktu se provede', function () {
    GrantedAreas::install(true);
    $actions = app(Actions::class);
    $actor = ceilingAssistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null));

    expect($actions->run($actor, new CommitToCustomer)->outcome)->toBe(Outcome::Ok)
        ->and($actions->run($actor->under(VerdictCeiling::gate(Verdict::Propose, null)), new VratData)->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([CommitToCustomer::class]);
});

it('povolení jen pro jednoho zákazníka nepustí pod stropem akci bez zákazníka', function () {
    GrantedAreas::install(true, onlyFor: '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c99');
    $actor = ceilingAssistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c99'));

    $result = app(Actions::class)->run($actor, new CommitToCustomer);

    expect([$result->outcome, $result->data['code']])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and(GrantedAreas::$scopes)->toBe([null])
        ->and(RiskActions::$executed)->toBe([]);
});

it('bez stropu (akce parťáka mimo bránu) se akce chová jako dřív; schválený příkaz a šablona režimu mají strop výslovně', function (?VerdictCeiling $ceiling) {
    GrantedAreas::install(false);
    $actor = ceilingAssistant($ceiling);

    $commit = app(Actions::class)->run($actor, new CommitToCustomer);
    $discount = app(Actions::class)->run($actor, new GiveDiscount);

    // Odmítnutí třídy rizika (zákazník nikdy) platí se stropem i bez něj.
    expect($commit->outcome)->toBe(Outcome::Ok)
        ->and([$discount->outcome, $discount->data['code']])->toBe([Outcome::Rejected, RiskDecision::FORBIDDEN_FOR_CUSTOMER])
        ->and(RiskActions::$executed)->toBe([CommitToCustomer::class]);
})->with([
    'bez stropu' => [null],
    'schválený odložený příkaz' => [VerdictCeiling::approved()],
    'šablona režimu' => [VerdictCeiling::template()],
]);

it('strop s povolením oblasti pouští parťáka za stranu řemeslníka; bez povolení, mimo bránu ani schválený příkaz ne', function () {
    $company = Firmy::vytvor('Hájek podlahy')->id;

    expect(Actor::assistant($company)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null))->actsWithGrant())->toBeTrue()
        ->and(Actor::assistant($company)->under(VerdictCeiling::gate(Verdict::Execute, null))->actsWithGrant())->toBeFalse()
        ->and(Actor::assistant($company)->under(VerdictCeiling::gate(Verdict::Propose, null))->actsWithGrant())->toBeFalse()
        ->and(Actor::assistant($company)->under(VerdictCeiling::approved())->actsWithGrant())->toBeFalse()
        ->and(Actor::assistant($company)->actsWithGrant())->toBeFalse()
        ->and(Actor::system($company)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null))->actsWithGrant())->toBeFalse();
});
