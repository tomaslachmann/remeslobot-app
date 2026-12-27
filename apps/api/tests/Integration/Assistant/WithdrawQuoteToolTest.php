<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\WithdrawQuote\WithdrawQuoteTool;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Quotes;

/*
 * Stažení odeslané nabídky z věty řemeslníka (#1541) přes šev tahu s fake modelem: Bára zavolá `withdraw_quote`
 * s `quote_id` odeslané nabídky a kód založí kartu „Stáhnout nabídku?“ bez podpisu. Že model z „stáhni tu nabídku“
 * pozná, kterou nabídku, a u dvou odeslaných nabídek se zeptá, měří eval. Nabídka z `Quotes::content()`: 20 m² vinylu
 * po 350 Kč, 7 000 Kč, odeslaná (verze agregátu 2).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „stáhni tu nabídku“ (ID i adresa `quotes/…`) | karta bez podpisu nad dnešní verzí; Bára dostane text karty; nabídka dál čeká na zákazníka |
 * | totéž volání znovu (nová zpráva) | stejná čekající karta, nic nového |
 * | karta jiné odeslané nabídky téhož zákazníka | čekající karta první nabídky zůstane |
 * | úprava nabídky přes draft_quote (nová verze) | čekající karta stažení se stáhne, Bára dostane, ať zavolá withdraw_quote znovu; nová karta nad novou verzí |
 * | přijatá nabídka | karta nevznikne, Bára dostane důvod a ať to řekne |
 * | koncept, odmítnutá, už stažená | karta nevznikne, nic se nestáhne, Bára dostane důvod a stav z `list_records` |
 * | nabídka neznámá nebo cizí firmy | karta nevznikne, Bára dostane, že nabídku nenajde |
 * | zákaznický rozhovor, Hlídač | nástroj nemá (ToolCatalogTest) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = DocumentDrafts::job($company);
    // Odeslaná nabídka zakázky s platností za 30 dní.
    $this->sentQuote = function () use ($company): string {
        $id = (string) CompanyActions::run($company, new CreateQuote($this->job, Quotes::content()))->data['quote_id'];
        CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(30), $id]));
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    };
    $this->quote = ($this->sentQuote)();
    BlindFake::knows($this->quote, 'quote_id odeslané nabídky z výsledku list_records');
    // Řemeslník napíše větu a Bára zavolá nástroj [jméno, vstup]; vrátí výsledky nástrojů [text, chyba].
    $this->call = function (array ...$calls): array {
        $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_withdraw_{$i}"), $calls, array_keys($calls));
        $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Stáhni tu nabídku pro Nováka.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->withdraw = fn (?string $quote = null): array => [WithdrawQuoteTool::NAME, ['quote_id' => $quote ?? $this->quote]];
    // Karty stažení nabídky firmy: stav, nabídka, verze a podpis.
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', WithdrawQuoteCommand::NAME)->orderBy('created_at')->get()
        ->map(fn (Proposal $card) => [$card->status, data_get($card->payload, 'command.input.quote_id'), data_get($card->payload, 'command.input.expected_version'), $card->requires_signature])->all());
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('„stáhni tu nabídku“ založí kartu bez podpisu nad dnešní verzí; Bára dostane text karty a nabídka dál čeká', function (Closure $quote) {
    [[$text, $error]] = ($this->call)(($this->withdraw)($quote($this->quote)));

    expect($error)->toBeFalse()
        ->and($text)->toContain('Řemeslníka se ptáš: „Stáhnout nabídku na 7 000 Kč (Jan Novák, ')
        ->and($text)->toContain('Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.')
        ->and(($this->cards)())->toBe([[ProposalStatus::Pending, $this->quote, 2, false]])
        ->and(Quotes::load($this->scene->company, $this->quote)->state)->toBe(Quote::SENT);
})->with([
    'ID' => [fn (string $quote) => $quote],
    'adresa' => [fn (string $quote) => "quotes/{$quote}"],
]);

it('totéž volání znovu nechá stejnou čekající kartu', function () {
    ($this->call)(($this->withdraw)());

    [[$text, $error]] = ($this->call)(($this->withdraw)());

    expect($error)->toBeFalse()
        ->and($text)->not->toContain(CommandCards::REPLACED)
        ->and(($this->cards)())->toBe([[ProposalStatus::Pending, $this->quote, 2, false]]);
});

it('karta jiné odeslané nabídky téhož zákazníka čekající kartu nenahradí', function () {
    ($this->call)(($this->withdraw)());
    $other = ($this->sentQuote)();
    BlindFake::knows($other, 'druhá odeslaná nabídka téhož zákazníka');

    [[$text, $error]] = ($this->call)(($this->withdraw)($other));

    expect($error)->toBeFalse()
        ->and($text)->not->toContain(CommandCards::REPLACED)
        ->and(($this->cards)())->toBe([[ProposalStatus::Pending, $this->quote, 2, false], [ProposalStatus::Pending, $other, 2, false]]);
});

it('úprava nabídky přes draft_quote stáhne zastaralou kartu stažení a nová karta vznikne nad novou verzí', function () {
    ($this->call)(($this->withdraw)());
    $lines = [['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => 'square_metre', 'unit_price' => 300, 'price_list_item_id' => null, 'vat_code' => null, 'line_key' => 1]];

    [[$edited, $editError]] = ($this->call)([DraftQuoteTool::NAME, ['quote_id' => $this->quote, 'job_id' => null, 'name' => null, 'person_id' => null, 'lines' => $lines, 'valid_days' => null]]);
    $afterEdit = ($this->cards)();
    [[$text, $error]] = ($this->call)(($this->withdraw)());

    expect($editError)->toBeFalse()
        ->and($edited)->toEndWith(WithdrawQuoteTool::STALE_WITHDRAWN)
        ->and($afterEdit)->toBe([[ProposalStatus::Withdrawn, $this->quote, 2, false]])
        ->and($error)->toBeFalse()
        // Zákazník pořád vidí odeslanou verzi: karta říká její částku, ne částku nového konceptu.
        ->and($text)->toContain('„Stáhnout nabídku na 7 000 Kč')->not->toContain(CommandCards::REPLACED)
        ->and(($this->cards)())->toBe([[ProposalStatus::Withdrawn, $this->quote, 2, false], [ProposalStatus::Pending, $this->quote, 3, false]]);
});

it('nabídku, kterou by stažení odmítlo, karta nestáhne a Bára dostane důvod', function (Closure $prepare, string $said) {
    $prepare($this->scene->company, $this->quote);

    [[$text, $error]] = ($this->call)(($this->withdraw)());

    expect([$text, $error])->toBe([WithdrawQuoteTool::NOT_PROPOSED.$said, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'přijatá' => [fn ($company, string $quote) => Quotes::setState($company, $quote, Quote::ACCEPTED),
        'Přijatou nabídku už stáhnout nejde.'.WithdrawQuoteTool::HINTS['quote_closed']],
    'odmítnutá' => [fn ($company, string $quote) => Quotes::setState($company, $quote, Quote::DECLINED),
        'Stáhnout jde jen odeslanou nabídku, která čeká na zákazníka.'.WithdrawQuoteTool::HINTS['quote_not_withdrawable']],
    'už stažená' => [fn ($company, string $quote) => expect(Quotes::run($company, new WithdrawQuote($quote, 2))->ok())->toBeTrue(),
        'Stáhnout jde jen odeslanou nabídku, která čeká na zákazníka.'.WithdrawQuoteTool::HINTS['quote_not_withdrawable']],
]);

it('koncept, který zákazník nedostal, nic nestáhne a Bára dostane důvod', function () {
    $draft = (string) CompanyActions::run($this->scene->company, new CreateQuote($this->job, Quotes::content('Pokládka dlažby')))->data['quote_id'];
    BlindFake::knows($draft, 'koncept nabídky z výsledku draft_quote');

    [[$text, $error]] = ($this->call)(($this->withdraw)($draft));

    expect([$text, $error])->toBe([WithdrawQuoteTool::NOT_PROPOSED.'Stáhnout jde jen odeslanou nabídku, která čeká na zákazníka.'.WithdrawQuoteTool::HINTS['quote_not_withdrawable'], true])
        ->and(($this->cards)())->toBe([])
        ->and(Quotes::load($this->scene->company, $draft)->state)->toBe(Quote::DRAFT);
});

it('neznámá nebo cizí nabídka: karta nevznikne a Bára dostane, že nabídku nenajde', function (Closure $quote) {
    $id = $quote();
    BlindFake::knows($id, 'nabídka, kterou Bára poslala omylem');

    [[$text, $error]] = ($this->call)(($this->withdraw)($id));

    expect([$text, $error])->toBe([WithdrawQuoteTool::NOT_PROPOSED.WithdrawQuoteTool::NO_QUOTE, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'neznámá' => [fn () => '0190a5a0-0000-7000-8000-000000000001'],
    'cizí firmy' => [function () {
        $company = Companies::create('Svoboda');
        $id = Quotes::create($company);
        expect(Quotes::run($company, SendQuote::direct($id, 1))->ok())->toBeTrue();

        return $id;
    }],
]);
