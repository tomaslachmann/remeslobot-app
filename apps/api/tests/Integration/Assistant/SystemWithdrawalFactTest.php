<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;

/*
 * Stažení karty systémem bez člověka (#1717 A3, zakladatel 18. 12. 2026: „Fakt jen pro Báru (Doporučeno)“): Bára o tom
 * dostane fakt ve svých podkladech, v rozhovoru pro řemeslníka se nic nového neukáže a tah to nespustí. Všechna volající
 * místa (doručenka, karta bez smyslu, odpojená místnost, nahrazení…) jdou přes jedno stažení parťákem (`WithdrawProposal`),
 * proto se tu zkouší cesty podle toho, za koho se stahuje, ne podle volajícího. Kartu z jeho rozhovoru hlídá
 * `CardReplacementFactTest`, zrušení člověkem `CardEditRecordTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | systém stáhne kartu z místnosti (bez místa v rozhovoru) | důvod `system` bez `for`; žádný záznam v rozhovoru, žádný tah; výsledek karty nese `withdrawn: {by: system}` |
 * | Bára za řemeslníka stáhne kartu z místnosti (nahrazení v jeho tahu) | výsledek od systému v jeho rozhovoru bez tahu; výsledek karty nese `withdrawn: {by: system}` |
 * | Bára nahradí otázku (`SupersedeProposal`) | předchůdce má důvod `system` a výsledek `withdrawn` s novou kartou (`new_card_id`); nástupce nese `replaces` beze změny |
 * | opakování stažení se stejným klíčem | jeden záznam |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->room = Proposals::room($this->company);
    // Konzumenti logu začínají od teď: první běh je postaví na konec logu, ať stažení zpracují.
    app(EventConsumers::class)->run();
});

afterEach(function () {
    Turns::repairInserts();
});

/** Stáhne kartu `$card` za aktéra `$actor` a nechá doběhnout konzumenty logu (stažení i vyřízení). */
function systemWithdrawalRun(mixed $test, Actor $actor, string $card, ?string $key = null): void
{
    expect(app(DomainProposals::class)->withdraw($actor, $card, $key ?? (string) Str::uuid7())->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Výsledek karty `$card`, jak ho Bára dostane v historii a ve vstupu tahu. */
function systemWithdrawalOutcome(mixed $test, string $card): array
{
    return CompanyContext::run($test->company->id, fn () => app(CardOutcomes::class)->of([$card => Proposals::load($test->company, $card)])[$card] ?? []);
}

it('systém stáhne kartu z místnosti: fakt u výsledku karty, v rozhovoru nic, tah nevznikne', function () {
    $card = Proposals::approval($this->company, $this->room);
    $before = TradesmanTurns::entries($this->scene);

    systemWithdrawalRun($this, Actor::assistant($this->company->id), $card);

    expect(Proposals::load($this->company, $card)->withdrawal)->toBe(['facts' => [], 'reason' => 'system'])
        ->and(TradesmanTurns::entries($this->scene))->toBe($before)
        ->and(systemWithdrawalOutcome($this, $card)['withdrawn'] ?? null)->toBe(['by' => 'system'])
        ->and(systemWithdrawalOutcome($this, $card)['result'] ?? null)->toBe('withdrawn');
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('Bára za řemeslníka stáhne kartu z místnosti: výsledek od systému v jeho rozhovoru bez tahu', function () {
    $card = Proposals::approval($this->company, $this->room);
    $before = TradesmanTurns::entries($this->scene);

    systemWithdrawalRun($this, Actor::assistantFor($this->company->id, $this->scene->workerId), $card);

    expect(Proposals::load($this->company, $card)->withdrawal)->toBe(['for' => strtolower($this->scene->workerId), 'facts' => [], 'reason' => 'system'])
        ->and(TradesmanTurns::entries($this->scene))->toBe([...$before, ['proposal_outcome', []]])
        ->and(systemWithdrawalOutcome($this, $card)['withdrawn'] ?? null)->toBe(['by' => 'system']);
    Queue::assertNotPushed(RunAssistantTurn::class);
});

it('Bára nahradí otázku: předchůdce nese, že ho stáhl systém, a novou kartu', function () {
    $prior = Proposals::supersededByAssistant($this->company, $this->room);
    Turns::drainEvents();
    $successor = CompanyContext::run($this->company->id, fn () => (string) Proposal::query()->where('supersedes_id', $prior)->value('id'));

    expect(Proposals::load($this->company, $prior)->withdrawal['reason'] ?? null)->toBe('system')
        ->and(systemWithdrawalOutcome($this, $prior)['withdrawn'] ?? null)->toBe(['by' => 'system', 'new_card_id' => $successor]);
});

it('opakování stažení se stejným klíčem zapíše jeden záznam', function () {
    $card = Proposals::approval($this->company, $this->room);
    $before = TradesmanTurns::entries($this->scene);
    $actor = Actor::assistantFor($this->company->id, $this->scene->workerId);
    $key = (string) Str::uuid7();

    systemWithdrawalRun($this, $actor, $card, $key);
    systemWithdrawalRun($this, $actor, $card, $key);

    expect(TradesmanTurns::entries($this->scene))->toBe([...$before, ['proposal_outcome', []]]);
});
