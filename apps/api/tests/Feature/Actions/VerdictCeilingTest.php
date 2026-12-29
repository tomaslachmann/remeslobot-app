<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\ReturnData;
use Tests\Support\Companies;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GiveDiscount;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Risk\UndeclaredCommit;

/*
 * Strop verdiktu (#344) přes šev `Actions::run`: akce parťáka přísnější, než brána pustila, se
 * odmítne a nic se neprovede; bez stropu (parťák mimo nástroj) se akce chová jako dřív; schválený
 * odložený příkaz a šablona režimu mají výslovný strop. Rozsah zákazníka na skutečných termínech
 * hlídá `CustomerConversationGrantTest`.
 */

beforeEach(function () {
    RiskActions::$executed = [];
});

/** Parťák v rozhovoru se zákazníkem firmy (nejedná za uživatele). */
function ceilingAssistant(?VerdictCeiling $ceiling): Actor
{
    [$a] = Companies::two();
    $actor = Actor::assistant($a->id);

    return $ceiling === null ? $actor : $actor->under($ceiling);
}

it('akce parťáka přísnější než strop verdiktu brány se odmítne a nic se neprovede', function (Verdict $gate, bool $granted) {
    GrantedAreas::install($granted);
    $actor = ceilingAssistant(VerdictCeiling::gate($gate, null, $granted));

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
    $actor = ceilingAssistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true));

    expect($actions->run($actor, new CommitToCustomer)->outcome)->toBe(Outcome::Ok)
        ->and($actions->run(Actor::assistant((string) $actor->companyId)->under(VerdictCeiling::gate(Verdict::Propose, null, false)), new ReturnData)->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([CommitToCustomer::class]);
});

it('povolení jen pro jednoho zákazníka nepustí pod stropem akci bez zákazníka', function () {
    GrantedAreas::install(true, onlyFor: '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c99');
    $actor = ceilingAssistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, '0194f1d2-7c1e-7a3b-9c4d-5e6f7a8b9c99', true));

    $result = app(Actions::class)->run($actor, new CommitToCustomer);

    expect([$result->outcome, $result->data['code']])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING])
        ->and(GrantedAreas::$scopes)->toBe([null])
        ->and(RiskActions::$executed)->toBe([]);
});

it('akce, která dohodám neřekne, čeho se týká, pod stropem brány povolení oblasti nedostane (fail-closed); s výslovným stropem projde', function () {
    GrantedAreas::install(true);
    $gate = app(Actions::class)->run(ceilingAssistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true)), new UndeclaredCommit);

    expect([$gate->outcome, $gate->data['code'], $gate->data['verdict']])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING, 'propose'])
        ->and(GrantedAreas::$asked)->toBe([])
        ->and(RiskActions::$executed)->toBe([])
        ->and(app(Actions::class)->run(ceilingAssistant(VerdictCeiling::explicit()), new UndeclaredCommit)->outcome)->toBe(Outcome::Ok)
        ->and(RiskActions::$executed)->toBe([UndeclaredCommit::class]);
});

it('bez stropu (akce parťáka mimo nástroj) se akce chová jako dřív; schválený příkaz a šablona režimu mají výslovný strop', function (?VerdictCeiling $ceiling) {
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
    'výslovný strop (schválený příkaz, šablona režimu)' => [VerdictCeiling::explicit()],
]);

it('sleva je vždy na potvrzení i pod stropem s povolením: parťák za uživatele ji neprovede', function () {
    GrantedAreas::install(true);
    [$a] = Companies::two();
    $user = Companies::user();
    Companies::addMember($a, $user, 'member');
    $actor = Actor::assistantFor($a->id, $user->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true));

    $result = app(Actions::class)->run($actor, new GiveDiscount);

    expect([$result->outcome, $result->data['code'], $result->data['risk_class']])->toBe([Outcome::Rejected, VerdictCeiling::ABOVE_CEILING, 'always_confirm'])
        ->and(RiskActions::$executed)->toBe([]);
});

it('povolení oblasti nese strop výslovným příznakem z brány, ne odvozením z „proveď a oznam“', function () {
    $company = Companies::create('Hájek podlahy')->id;
    $assistant = fn (VerdictCeiling $ceiling) => Actor::assistant($company)->under($ceiling)->actsWithGrant();

    expect($assistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true)))->toBeTrue()
        // Proveď a oznam bez povolení (tabulka brány #345 ho může dát i jinak) hranice neuvolní.
        ->and($assistant(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, false)))->toBeFalse()
        // Příznak bez provedení nic neznamená.
        ->and($assistant(VerdictCeiling::gate(Verdict::Propose, null, true)))->toBeFalse()
        ->and($assistant(VerdictCeiling::gate(Verdict::Execute, null, false)))->toBeFalse()
        ->and($assistant(VerdictCeiling::explicit()))->toBeFalse()
        ->and($assistant(VerdictCeiling::freeOnly()))->toBeFalse()
        ->and(Actor::assistant($company)->actsWithGrant())->toBeFalse()
        ->and(Actor::system($company)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, null, true))->actsWithGrant())->toBeFalse();
});

it('strop jde aktérovi jen nastavit, ne vyměnit', function () {
    $actor = Actor::assistant(Companies::create('Hájek podlahy')->id)->under(VerdictCeiling::freeOnly());

    expect(fn () => $actor->under(VerdictCeiling::explicit()))->toThrow(LogicException::class, 'jen nastavit');
});
