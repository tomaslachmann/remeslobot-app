<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Types\ProposalWording;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Foundation\Testing\Wormhole;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Záznam v rozhovoru o ruční úpravě položek na kartě faktury (#2055; z #1490, zakladatel 13. 12. 2026: „Sloučit,
 * záznam později (Doporučeno)“). Koncept: neplátce, 2 ks baterie po 1 400 Kč, karta „Vystavit a poslat“ v místnosti
 * zákazníka; položky přepíše řemeslník scény.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přepsaná cena | v jeho rozhovoru výsledek staré karty od systému bez tahu; další tah ho má v historii: stažená, `edited_on_card` s novou kartou a kdo ji upravil (`by`) |
 * | koncept teď vystavit nejde (převodem bez účtu) | záznam bez nové karty, `edited_on_card` nese, kdo ji upravil a co brání (`blockers`) |
 * | schválení nové karty (#1717) | další tah má u výsledku nové karty `replaces`: starou kartu, `card_edit` a `by`; znění staré karty jen jednou, u jejího výsledku; stará karta mimo okno: znění nese nástupce |
 * | dvě úpravy po sobě (A → B → C), schválení C | C nese jen přímého předchůdce B, B nese A a `edited_on_card` s C; každé znění v historii jednou |
 * | odmítnutí nové karty větou v rozhovoru | vstup tahu (výsledek od systému) nese `replaces` se zněním staré karty a `answered_via: conversation` |
 * | Bára nahradí svou otázku (`SupersedeProposal`) | nástupce nese jen `card_id` a `text`, bez `reason` a `by` |
 * | stažení bez důvodu (zrušení člověkem) | žádný záznam při stažení ani po vyřízení, jako dřív; stažení systémem bez člověka hlídá `SystemWithdrawalFactTest` (#1717 A3) |
 * | zastaralá verze (konflikt) | žádný záznam, karta čeká dál bez důvodu stažení |
 * | opakování se stejným klíčem | jeden záznam |
 *
 * Výsledky zapisuje konzument logu a tah má vlastní spojení, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->card = fn (PaymentMethod $method = PaymentMethod::Cash): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $this->draft, $method)], text: null);
    // Konzumenti logu začínají od teď: první běh je postaví na konec logu, ať úpravu karty zpracují.
    app(EventConsumers::class)->run();
});

afterEach(function () {
    Turns::repairInserts();
});

/** Řemeslník scény přepíše cenu položky karty `$card` na `$price`; konzumenti logu pak doběhnou. */
function cardEditRevise(mixed $test, string $card, int $price = 150000, ?int $version = null, ?string $key = null): RevisedCard
{
    $revised = CompanyContext::run($test->company->id, function () use ($test, $card, $price, $version, $key) {
        $proposal = Proposals::load($test->company, $card);

        return app(CardLineEditors::class)->of($proposal)->revise(
            Actor::tradesman($test->company->id, $test->scene->workerId),
            $proposal,
            $version ?? DocumentDrafts::load($test->company, $test->draft)->version,
            [['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => $price, 'vat_code' => null]],
            $key ?? (string) Str::uuid7(),
        );
    });
    // Výsledek do rozhovoru zapíše už stažení (#1717), vyřízení exekutorem doběhne ve druhém běhu.
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    return $revised;
}

/** Výsledky karet od systému v jeho rozhovoru: obsah záznamu `proposal_outcome`. */
function cardEditOutcomes(mixed $test): array
{
    return array_values(array_map(fn (array $entry) => $entry[1], array_filter(TradesmanTurns::entries($test->scene), fn (array $entry) => $entry[0] === 'proposal_outcome')));
}

/** Výtah výsledku karty `$card` v historii dalšího tahu (část o rozhovoru z prvního promptu). */
function cardEditNextTurnOutcome(mixed $test, string $card): ?array
{
    $model = TradesmanTurns::ask($test->scene, 'Jak to vypadá s fakturou?', [Reply::withText('Čeká na tebe.')]);
    $history = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];
    $briefs = array_values(array_filter($history, fn (array $brief) => isset($brief['outcome']['edited_on_card']) || ($brief['proposal_id'] ?? null) === $card));

    return $briefs[0]['outcome'] ?? null;
}

it('přepsaná cena: výsledek staré karty v jeho rozhovoru bez tahu a další tah vidí novou kartu', function () {
    $old = ($this->card)();

    $new = cardEditRevise($this, $old)->proposalId;

    expect($new)->not->toBeNull()
        ->and(cardEditOutcomes($this))->toBe([[]])
        ->and(Proposals::load($this->company, (string) $new)->supersedes_id)->toBe($old);
    Queue::assertNotPushed(RunAssistantTurn::class);

    $outcome = cardEditNextTurnOutcome($this, $old);
    expect([$outcome['type'] ?? null, $outcome['result'] ?? null, $outcome['edited_on_card'] ?? null])->toBe(['approval', 'withdrawn', ['new_card_id' => $new, 'by' => 'tradesman']])
        ->and($outcome)->not->toHaveKey('answer');
});

it('schválení nové karty: další tah dostane, co nová karta nahradila, kdo a proč (#1717)', function () {
    // Karta faktury se schvaluje podpisem; příkazy drží akce z konstruktoru, registr se proto postaví znovu.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    app()->forgetInstance(DeferredCommands::class);
    $old = ($this->card)();
    $new = (string) cardEditRevise($this, $old)->proposalId;
    $oldText = CompanyContext::run($this->company->id, fn () => app(ProposalWording::class)->of(Proposals::load($this->company, $old)));

    $signed = new DeviceSignature(Proposals::load($this->company, $new)->payload_hash, 'valid');
    expect(Proposals::answer($this->company, $this->scene->workerId, $new, ['decision' => 'approve'], $signed)->ok())->toBeTrue();
    Turns::drainEvents();
    // Schválená karta z místnosti tah nespouští (#802): výsledek má další tah v historii.
    $model = TradesmanTurns::ask($this->scene, 'Odešla ta faktura?', [Reply::withText('Odešla.')]);
    $history = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];
    $replaces = array_values(array_filter(array_map(fn (array $brief) => $brief['outcome']['replaces'] ?? null, $history)));

    // Znění staré karty nese v historii jen její výsledek; nástupce na ni odkazuje `card_id` (review #2125 L2).
    expect($oldText)->not->toBeNull()
        ->and($replaces)->toBe([['card_id' => $old, 'reason' => 'card_edit', 'by' => 'tradesman']])
        ->and(cardEditTexts($history, (string) $oldText))->toBe(1)
        ->and(cardEditBrief($history, $old)['outcome']['text'] ?? null)->toBe($oldText);

    // Stará karta mimo okno historie (vypadla nebo je jen v poznámkách): znění si nese nástupce (review #2125 r2 L2).
    $withoutOld = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->where(fn ($query) => $query->whereNull('proposal_id')->orWhere('proposal_id', '!=', $old))->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));
    expect(cardEditBrief($withoutOld, $new)['outcome']['replaces'] ?? null)->toBe(['card_id' => $old, 'text' => $oldText, 'reason' => 'card_edit', 'by' => 'tradesman']);
});

it('dvě úpravy po sobě: nová karta nese jen přímého předchůdce a každé znění je v historii jednou (#1717)', function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    app()->forgetInstance(DeferredCommands::class);
    $first = ($this->card)();
    $second = (string) cardEditRevise($this, $first)->proposalId;
    $third = (string) cardEditRevise($this, $second, 160000)->proposalId;
    $texts = CompanyContext::run($this->company->id, fn () => array_map(fn (string $card) => (string) app(ProposalWording::class)->of(Proposals::load($this->company, $card)), [$first, $second]));

    $signed = new DeviceSignature(Proposals::load($this->company, $third)->payload_hash, 'valid');
    expect(Proposals::answer($this->company, $this->scene->workerId, $third, ['decision' => 'approve'], $signed)->ok())->toBeTrue();
    Turns::drainEvents();
    $model = TradesmanTurns::ask($this->scene, 'Odešla ta faktura?', [Reply::withText('Odešla.')]);
    $history = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];

    expect(Proposals::load($this->company, $third)->supersedes_id)->toBe($second)
        ->and(cardEditBrief($history, $third)['outcome']['replaces'] ?? null)->toBe(['card_id' => $second, 'reason' => 'card_edit', 'by' => 'tradesman'])
        ->and(cardEditBrief($history, $second)['outcome']['replaces'] ?? null)->toBe(['card_id' => $first, 'reason' => 'card_edit', 'by' => 'tradesman'])
        ->and(cardEditBrief($history, $second)['outcome']['edited_on_card'] ?? null)->toBe(['new_card_id' => $third, 'by' => 'tradesman'])
        ->and(array_map(fn (string $text) => cardEditTexts($history, $text), $texts))->toBe([1, 1]);
});

it('odmítnutí nové karty větou: vstup tahu nese, co nová karta nahradila (#1717)', function () {
    $old = ($this->card)();
    $new = (string) cardEditRevise($this, $old)->proposalId;
    $oldText = CompanyContext::run($this->company->id, fn () => app(ProposalWording::class)->of(Proposals::load($this->company, $old)));

    $said = 'Tu fakturu zatím neposílej.';
    $answered = app(Actions::class)->run(Actor::assistantFor($this->company->id, $this->scene->workerId), new AnswerCardBySentence($new, ['decision' => 'decline'], $said, $said, awaitedInTurn: true), (string) Str::uuid7());
    expect($answered->ok())->toBeTrue();
    Turns::drainEvents();
    $model = FakeModel::swap([Reply::withText('Dobře, neposílám.')]);
    TradesmanTurns::run($this->scene);
    $inputs = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);
    $outcomes = array_values(array_filter(array_map(fn (array $input) => $input['outcome'] ?? null, $inputs)));

    expect($outcomes)->toHaveCount(1)
        ->and([$outcomes[0]['result'] ?? null, $outcomes[0]['answered_via'] ?? null])->toBe(['declined', 'conversation'])
        ->and($outcomes[0]['replaces'] ?? null)->toBe(['card_id' => $old, 'text' => $oldText, 'reason' => 'card_edit', 'by' => 'tradesman']);
});

it('Bára nahradí svou otázku: nástupce nese předchůdce a jeho znění, bez důvodu a aktéra (#1717)', function () {
    $prior = Proposals::supersededByAssistant($this->company, $this->room);
    $successor = CompanyContext::run($this->company->id, fn () => (string) Proposal::query()->where('supersedes_id', $prior)->value('id'));
    expect(Proposals::answer($this->company, $this->scene->workerId, $successor, ['option' => 'zítra'])->ok())->toBeTrue();
    Turns::drainEvents();

    $outcome = CompanyContext::run($this->company->id, fn () => app(CardOutcomes::class)->of([$successor => Proposals::load($this->company, $successor)])[$successor] ?? []);
    $priorText = CompanyContext::run($this->company->id, fn () => app(ProposalWording::class)->of(Proposals::load($this->company, $prior)));

    expect($priorText)->not->toBeNull()
        ->and($outcome['replaces'] ?? null)->toBe(['card_id' => $prior, 'text' => $priorText]);
});

it('zrušení člověkem: záznam v rozhovoru nevznikne při stažení ani po vyřízení, jako dřív', function () {
    Proposals::registerTestModules();
    $card = Proposals::approval($this->company, $this->room);
    app(EventConsumers::class)->run();
    $before = TradesmanTurns::entries($this->scene);
    (new Wormhole(25))->hours();
    Proposals::followUp();
    $cancelled = app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->company->id, $this->scene->workerId), $card, (string) Str::uuid7());
    expect($cancelled->ok())->toBeTrue();

    // První běh zpracuje stažení, vyřízení exekutorem doběhne až ve druhém.
    app(EventConsumers::class)->run();
    $afterWithdrawal = TradesmanTurns::entries($this->scene);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card)->withdrawal)->toBeNull()
        ->and(Proposals::load($this->company, $card)->outcome)->not->toBeNull()
        ->and($afterWithdrawal)->toBe($before)
        ->and(TradesmanTurns::entries($this->scene))->toBe($before);
});

/** Záznam historie, který nese výsledek karty `$card`. */
function cardEditBrief(array $history, string $card): array
{
    return array_values(array_filter($history, fn (array $brief) => ($brief['proposal_id'] ?? null) === $card && isset($brief['outcome'])))[0] ?? [];
}

/** Kolikrát historie nese znění `$text` (výsledek karty i `replaces`). */
function cardEditTexts(array $history, string $text): int
{
    return substr_count(json_encode($history, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

it('koncept teď vystavit nejde: záznam bez nové karty řekne, co brání', function () {
    $old = ($this->card)(PaymentMethod::Cashless);

    $revised = cardEditRevise($this, $old);

    expect($revised->proposalId)->toBeNull()
        ->and(cardEditOutcomes($this))->toBe([[]]);
    $edited = cardEditNextTurnOutcome($this, $old)['edited_on_card'] ?? null;
    expect($edited)->toBe(['new_card_id' => null, 'by' => 'tradesman', 'blockers' => $revised->blockers])
        ->and(array_column($revised->blockers, 'code'))->toBe(['bank_account_required']);
});

it('zastaralá verze: konflikt nic nezapíše a karta čeká dál', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    Issuing::draft($this->company, [Issuing::freeRow(120000)], $this->draft);

    $revised = cardEditRevise($this, $old, version: $version);

    expect($revised->failed?->ok())->toBeFalse()
        ->and(cardEditOutcomes($this))->toBe([])
        ->and(Proposals::load($this->company, $old)->withdrawal)->toBeNull();
});

it('opakování se stejným klíčem zapíše jeden záznam', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    $key = (string) Str::uuid7();

    $first = cardEditRevise($this, $old, version: $version, key: $key);
    $again = cardEditRevise($this, $old, version: $version, key: $key);

    expect($again->proposalId)->toBe($first->proposalId)
        ->and(cardEditOutcomes($this))->toBe([[]]);
});
