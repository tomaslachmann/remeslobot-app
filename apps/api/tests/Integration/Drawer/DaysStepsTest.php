<?php

use App\Domain\Actions\Actor;
use App\Domain\Events\EventConsumers;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Proposals;

/*
 * Šev 1 (#290): kroky v detailu dne jsou ty, které vznikly při návrzích v rozhovoru řemeslníka. Návrh
 * se vyřídí skutečně přes exekutora, který zapíše kroky „navrhl“ a „udělal“ s odkazem na návrh. Exekutor
 * je konzument logu a vidí jen commitnuté události, proto bez obalující transakce.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->room = Proposals::room($this->firm);
});

/** Schválený návrh, vyřízený exekutorem; vrací jeho ID. */
function drawerDaysSettledProposal(mixed $test): string
{
    $proposal = Proposals::approval($test->firm, $test->room);
    Proposals::answer($test->firm, $test->user->id, $proposal, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    return $proposal;
}

/** Odkaz na návrh v rozhovoru uživatele `$userId` (záznam `proposal_ref`). */
function drawerDaysRefer(mixed $test, string $proposal, string $userId): void
{
    expect(Conversations::append(Actor::assistantFor($test->firm->id, $userId), $userId, 'proposal_ref', [], proposalId: $proposal)->ok())->toBeTrue();
}

/** Druhy kroků v detailu dne `$date` (výchozí dnešek v Praze) pro čtenáře s tokenem `$token`. */
function drawerDaysSteps(mixed $test, ?string $token = null, ?string $date = null): array
{
    $date ??= now()->setTimezone('Europe/Prague')->toDateString();

    return array_map(fn (array $step) => $step['kind'], $test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->company}/drawer/days/{$date}")->assertOk()->json('steps'));
}

it('kroky návrhu, na který ukazuje můj rozhovor, jsou v detailu dne; kroky návrhu, který v něm není, ne', function () {
    $mine = drawerDaysSettledProposal($this);
    drawerDaysSettledProposal($this);
    drawerDaysRefer($this, $mine, $this->user->id);

    expect(drawerDaysSteps($this))->toBe(['proposed', 'did']);
});

it('kroky návrhu jsou v dni, kdy se zapsaly, i když na návrh rozhovor ukázal až později', function () {
    $written = now()->setTimezone('Europe/Prague')->toDateString();
    $proposal = drawerDaysSettledProposal($this);
    $this->travel(2)->days();
    drawerDaysRefer($this, $proposal, $this->user->id);

    expect(drawerDaysSteps($this, date: $written))->toBe(['proposed', 'did'])
        ->and(drawerDaysSteps($this))->toBe([]);
});

it('kolega ve firmě kroky návrhu z cizího rozhovoru nevidí', function () {
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $colleague, 'member');
    drawerDaysRefer($this, drawerDaysSettledProposal($this), $this->user->id);

    expect(drawerDaysSteps($this))->toBe(['proposed', 'did'])
        ->and(drawerDaysSteps($this, $colleagueToken))->toBe([]);
});
