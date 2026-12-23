<?php

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\DeclineAccess;
use App\Domain\AccessGrants\Actions\OfferAccess;
use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\OfferAccess\OfferAccessTool;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Question\Contents\AccessOffer\AccessOfferContent;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Tests\Support\Assistant\AccessScene;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;

/*
 * „Povolit“ na kartě nabídky přístupu (#1635, story #82 UC-3): telefon pošle udělení až po oprávnění systému, věta ani jádro
 * ho nahradit nesmí a Bára dostane pravdivě, že z uděleného kalendáře zatím nic nechodí (#498); kontakty už telefon synchronizuje (#238).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Povolit“ ťuknutím (kalendář, kontakty) | stav „uděleno“, karta vyřízená |
 * | oznámení a přesměrování hovorů | karta „Povolit“ nenabízí: ťuknutí je neplatná odpověď, Bára dostane, že povolit nejde |
 * | „Povolit“ větou | neplatná odpověď, karta čeká, stav se nezmění |
 * | `allow` odpovězený jádrem jako věta Báry (mimo filtr odpovědí větou) | příkaz karty ho odmítne, stav zůstane „nabídnuto“ |
 * | přístup už udělen | věta pro Báru s pravdivým faktem, karta nevznikne |
 * | udělený kalendář | podklady tahu nesou `note` (kontakty ne); blok přístupů se v nejhorším stavu vejde do 300 znaků |
 */

uses(CleanDatabase::class);

beforeEach(fn () => AccessScene::install($this));

afterEach(fn () => Turns::repairInserts());

it('„Povolit“ ťuknutím u kalendáře i kontaktů udělí přístup a kartu vyřídí', function (string $access) {
    ($this->offer)($access);
    ($this->answer)(($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);

    expect(($this->state)($access))->toBe('granted')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Answered->value);
})->with(['calendar', 'contacts']);

it('„Povolit“ u oznámení a přesměrování karta nenabízí: odpověď je neplatná a Bára dostane, že povolit nejde', function (string $access) {
    [$said] = ($this->offer)($access);
    $answered = Proposals::answer($this->company, $this->worker, ($this->cards)()[0]['id'], ['option' => AccessOfferContent::ALLOW]);
    Turns::drainEvents();

    expect($said)->toContain(OfferAccessTool::OFFERED_NOT_ALLOWABLE)
        ->and($answered->rejectionCode(''))->toBe('invalid_answer')
        ->and(($this->state)($access))->toBe('offered')
        ->and(($this->cards)()[0]['outcome'])->toBeNull();
})->with(['notifications', 'call_forwarding']);

it('„povol“ větou nic neudělí: smí jen ťuknutí v telefonu, karta čeká a přístup zůstane nabídnutý', function () {
    ($this->offer)();
    $card = ($this->cards)()[0]['id'];

    [[$said, $error]] = SentenceAnswers::turn($this, $this->scene, 'Jo, povol si ho.', Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'povol si ho', 'answer' => ['option' => 'allow']], id: 'call_answer'));

    expect($error)->toBeTrue()
        ->and($said)->toBe(AnswerCardTool::INVALID_ANSWER)
        ->and(($this->cards)()[0]['outcome'])->toBeNull()
        ->and(($this->state)())->toBe('offered');
});

it('udělený přístup Bára nenabídne', function () {
    ($this->grant)('calendar');

    [$said] = ($this->offer)();

    // Povolený kalendář: fakt, že z něj Bára zatím nic nečte, je samostatná pravdivá věta (#1635).
    expect($said)->toContain(OfferAccessTool::GRANTED)->toContain('Kalendář zatím nečteš.')
        ->and(($this->cards)())->toBe([])
        ->and(($this->state)())->toBe('granted');
});

it('`allow` odpovězený jádrem jako věta Báry přístup neudělí: příkaz karty odmítne odpověď se značkou systému', function () {
    ($this->offer)();
    $card = ($this->cards)()[0]['id'];
    $answerAsSentence = new class($card) implements Action, ConcernsNoCustomer, FreeForUser
    {
        public function __construct(public string $proposalId) {}

        public function handle(ActionContext $context): array
        {
            return Decisions::answerForUser($context, $this->proposalId, ['option' => AccessOfferContent::ALLOW], 'Jo, povol si ho.', 'povol si ho');
        }
    };

    $answered = CompanyActions::run($this->company, $answerAsSentence, actor: Actor::assistantFor($this->company->id, $this->worker));
    Turns::drainEvents();

    // Jádro odpověď přijalo, ale příkaz karty ji odmítl: karta nevyšla a přístup se neudělil.
    expect($answered->reason ?? $answered->rejectionCode(''))->toBe('')
        ->and(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(($this->state)())->toBe('offered');
});

it('udělený kalendář nese fakt, že z něj zatím nic nechodí; ostatní druhy ne', function (string $access, bool $notUsedYet) {
    ($this->grant)($access);
    $overview = CompanyContext::run($this->company->id, fn () => app(AccessGrants::class)->overview($this->worker, CarbonImmutable::now()))[$access];

    expect($overview['state'])->toBe('granted')
        ->and(isset($overview['note']))->toBe($notUsedYet);
})->with([['calendar', true], ['contacts', false], ['call_forwarding', false], ['notifications', false]]);

it('blok přístupů v nejhorším stavu (dva udělené s fakty, dva odmítnuté) se vejde do 300 znaků', function () {
    foreach (['calendar', 'contacts'] as $access) {
        ($this->grant)($access);
    }
    foreach (['notifications', 'call_forwarding'] as $access) {
        CompanyActions::run($this->company, new OfferAccess($access, $this->worker), actor: Actor::assistantFor($this->company->id, $this->worker));
        CompanyActions::run($this->company, new DeclineAccess($access), actor: Actor::tradesman($this->company->id, $this->worker));
    }
    $access = CompanyContext::run($this->company->id, fn () => app(AccessGrants::class)->overview($this->worker, CarbonImmutable::now()));

    expect(array_map(fn (array $grant): string => $grant['state'], $access))->toBe(['notifications' => 'declined', 'calendar' => 'granted', 'contacts' => 'granted', 'call_forwarding' => 'declined'])
        ->and(mb_strlen((string) json_encode($access, JSON_UNESCAPED_UNICODE)))->toBeLessThanOrEqual(300);
});
