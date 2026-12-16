<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\CardLines\RevisedCard;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Support\Tenancy\CompanyContext;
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

/*
 * Záznam v rozhovoru o ruční úpravě položek na kartě faktury (#2055; z #1490, zakladatel 13. 12. 2026: „Sloučit,
 * záznam později (Doporučeno)“). Koncept: neplátce, 2 ks baterie po 1 400 Kč, karta „Vystavit a poslat“ v místnosti
 * zákazníka; položky přepíše řemeslník scény.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přepsaná cena | v jeho rozhovoru výsledek staré karty od systému bez tahu; další tah ho má v historii: stažená, `edited_on_card` s novou kartou |
 * | koncept teď vystavit nejde (převodem bez účtu) | záznam bez nové karty, `edited_on_card` nese, co brání (`blockers`) |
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
    // Stažení vyřídí exekutor a teprve vyřízení zapíše výsledek do rozhovoru: dva běhy.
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
    expect([$outcome['type'] ?? null, $outcome['result'] ?? null, $outcome['edited_on_card'] ?? null])->toBe(['approval', 'withdrawn', ['new_card_id' => $new]])
        ->and($outcome)->not->toHaveKey('answer');
});

it('koncept teď vystavit nejde: záznam bez nové karty řekne, co brání', function () {
    $old = ($this->card)(PaymentMethod::Cashless);

    $revised = cardEditRevise($this, $old);

    expect($revised->proposalId)->toBeNull()
        ->and(cardEditOutcomes($this))->toBe([[]]);
    $edited = cardEditNextTurnOutcome($this, $old)['edited_on_card'] ?? null;
    expect($edited)->toBe(['new_card_id' => null, 'blockers' => $revised->blockers])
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
