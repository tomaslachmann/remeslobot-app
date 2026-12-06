<?php

use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Push\PushDigest;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Oznámení nečeká na potvrzení (#1822, ADR 0049 zásada 8; zakladatel 6. 12. 2026: „Ne, stačí zobrazit“): nemá
 * odpověď „Dobře.“, nepočítá se mezi čekající věci, ale Bára o něm ví (zásada 10). Čekají jen otázky a schválení, i když
 * oznámení nese zakázku (`job_id`: oznámení o domluveném termínu, karta poptávky).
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
    // Oznámení o domluveném termínu a karta poptávky nesou `job_id`, jako je zakládá produkční kód (TurnNotice::tell).
    $this->withJob = Proposals::id(Proposals::raise($company, 'notice', ['text' => 'Domluvila jsem termín. Když se ti nehodí, napiš mi.', 'job_id' => (string) Str::uuid7()], $this->room));
});

/**
 * @param  callable(): mixed  $read
 */
function asTradesman(mixed $test, callable $read): mixed
{
    return UserContext::run($test->userId, fn () => CompanyContext::run($test->company, $read));
}

it('čekají dvě otázky; oznámení, i to s `job_id`, se nepočítá', function () {
    $open = asTradesman($this, fn () => app(DomainProposals::class)->open()->count());
    $ids = asTradesman($this, fn () => array_map(fn (OpenProposal $card) => $card->proposal->id, app(DomainProposals::class)->waiting()));

    expect($open)->toBe(2)
        ->and($ids)->toEqualCanonicalizing($this->questions);
});

it('oznámení, které ještě stojí ve stavu čekající, se nepočítá, ale Hlídač ho dál dohledá mezi nepřečtenými', function () {
    $stuck = Proposals::load(Companies::find($this->company), $this->notices[0]);
    $this->travel(48)->hours();
    Proposals::followUp();
    $unread = asTradesman($this, fn () => array_map(fn (Proposal $notice) => $notice->id, app(PendingProposals::class)->ofMerged(new SubjectRef('room', $this->room), 'notice')));

    expect($stuck->status)->toBe(ProposalStatus::Pending)
        ->and(asTradesman($this, fn () => app(DomainProposals::class)->open()->whereKey($stuck->id)->exists()))->toBeFalse()
        ->and($unread)->toContain($stuck->id)
        ->and(Proposals::load(Companies::find($this->company), $stuck->id)->reminded_at)->toBeNull();
});

it('kontext Báry nese čekající karty bez oznámení a oznámení zvlášť v `recent_notices`, nepočítaná mezi čekající', function () {
    $context = asTradesman($this, fn () => app(WaitingProposals::class)->of($this->userId, 'Europe/Prague'));

    expect(array_column($context['open_proposals'], 'id'))->toEqualCanonicalizing($this->questions)
        ->and($context)->not->toHaveKey('open_proposals_not_listed')
        ->and(array_column($context['recent_notices'], 'id'))->toEqualCanonicalizing([...$this->notices, $this->withJob])
        ->and(collect($context['recent_notices'])->firstWhere('id', $this->notices[0])['payload'])->toBe(['text' => 'Domluvila jsem termín 1.']);
});

it('výpis pro aplikaci nese každé oznámení s `informs_only`, aby je aplikace ukázala bez tlačítka a nepočítala', function () {
    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/proposals")->assertOk();
    $informing = collect($list->json('proposals'))->filter(fn (array $card) => ($card['informs_only'] ?? false) === true)->pluck('id')->all();

    expect($list->json('proposals.*.id'))->toHaveCount(8)
        ->and($informing)->toEqualCanonicalizing([...$this->notices, $this->withJob])
        ->and(collect($list->json('proposals'))->firstWhere('id', $this->questions[0]))->not->toHaveKey('informs_only');
    ApiContract::matches($list, 'GET', '/companies/{company}/proposals');
});

it('push na zamčené obrazovce nese i oznámení, ale „Čeká na tebe“ počítá jen otázky', function () {
    $waiting = asTradesman($this, fn () => app(DomainProposals::class)->waiting(listing: Listing::Everything));
    $message = app(PushDigest::class)->build($waiting, CarbonImmutable::parse('2026-12-06 08:00:00'), $this->company);

    expect($message?->body)->toContain('Čeká na tebe: 2 věci')
        ->and($message?->body)->not->toContain('Čeká na tebe: 8');
});
