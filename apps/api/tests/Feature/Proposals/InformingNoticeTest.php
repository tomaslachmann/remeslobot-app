<?php

use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Oznámení nečeká na potvrzení (#1822, ADR 0049 zásada 8; zakladatel 6. 12. 2026: „Ne, stačí zobrazit“): nemá
 * odpověď „Dobře.“, nepočítá se mezi čekající věci ani do kontextu Báry; ve výpisu pro aplikaci je jen zpráva.
 * Karta poptávky (oznámení s `job_id`) je věc, na kterou řemeslník reaguje, a čeká dál.
 */

beforeEach(function () {
    $this->travelTo('2026-12-06 09:00:00');
    Proposals::registerTestModules();
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $company = Companies::find($this->company);
    $this->room = Proposals::room($company);
    $this->questions = [Proposals::question($company, $this->room), Proposals::question($company, $this->room)];
    $this->notices = array_map(fn (int $number) => Proposals::id(Proposals::raise($company, 'notice', ['text' => "Domluvila jsem termín {$number}."], $this->room)), range(1, 5));
    $this->enquiry = Proposals::id(Proposals::raise($company, 'notice', ['text' => 'Nová poptávka.', 'job_id' => (string) Str::uuid7()], $this->room));
});

/**
 * @param  callable(): mixed  $read
 */
function asTradesman(mixed $test, callable $read): mixed
{
    return UserContext::run($test->userId, fn () => CompanyContext::run($test->company, $read));
}

it('čtyři čekající věci jsou dvě otázky a karta poptávky, pět oznámení se nepočítá', function () {
    $open = asTradesman($this, fn () => app(DomainProposals::class)->open()->count());
    $ids = asTradesman($this, fn () => array_map(fn (OpenProposal $card) => $card->proposal->id, app(DomainProposals::class)->waiting()));

    expect($open)->toBe(3)
        ->and($ids)->toEqualCanonicalizing([...$this->questions, $this->enquiry]);
});

it('oznámení, které ještě stojí ve stavu čekající, se nepočítá ani nepřipomíná, ale dál je dohledatelné', function () {
    $stuck = Proposals::load(Companies::find($this->company), $this->notices[0]);
    $this->travel(48)->hours();
    Proposals::followUp();

    expect($stuck->status)->toBe(ProposalStatus::Pending)
        ->and(asTradesman($this, fn () => app(DomainProposals::class)->open()->whereKey($stuck->id)->exists()))->toBeFalse()
        ->and(asTradesman($this, fn () => app(DomainProposals::class)->pending()->whereKey($stuck->id)->exists()))->toBeTrue()
        ->and(Proposals::load(Companies::find($this->company), $stuck->id)->reminded_at)->toBeNull();
});

it('kontext Báry nese jen čekající věci: oznámení mezi čekajícími kartami není', function () {
    $context = asTradesman($this, fn () => app(WaitingProposals::class)->of($this->userId, 'Europe/Prague'));

    expect(array_column($context['open_proposals'], 'id'))->toEqualCanonicalizing([...$this->questions, $this->enquiry])
        ->and($context)->not->toHaveKey('open_proposals_not_listed');
});

it('výpis pro aplikaci nese oznámení označená `informs_only`, aby je aplikace ukázala bez tlačítka a nepočítala', function () {
    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk();
    $informing = collect($list->json('proposals'))->filter(fn (array $card) => ($card['informs_only'] ?? false) === true)->pluck('id')->all();

    expect($list->json('proposals.*.id'))->toHaveCount(8)
        ->and($informing)->toEqualCanonicalizing($this->notices)
        ->and(collect($list->json('proposals'))->firstWhere('id', $this->enquiry))->not->toHaveKey('informs_only')
        ->and(collect($list->json('proposals'))->firstWhere('id', $this->questions[0]))->not->toHaveKey('informs_only');
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
});
