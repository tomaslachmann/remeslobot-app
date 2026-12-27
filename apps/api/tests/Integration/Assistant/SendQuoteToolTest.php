<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\SendQuote\QuoteSendCards;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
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
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Odeslání nabídky z věty řemeslníka (#1531) přes šev tahu s fake modelem: Bára zavolá `send_quote` s `quote_id`
 * z výsledku `draft_quote` a kód založí kartu „Poslat nabídku?“ nad poslední verzí nabídky s podpisem. Že model
 * z „pošli to“ pozná, kterou nabídku, měří eval. Nabídka z `Quotes::content()`: 20 m² vinylu po 350 Kč, 7 000 Kč,
 * platnost za 30 dní.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „pošli to Novákovi“ (ID i adresa `quotes/…`) | karta s podpisem; Bára dostane text karty; nic neodejde |
 * | totéž volání znovu (nová zpráva) | stejná čekající karta, nic nového |
 * | úprava konceptu přes `draft_quote` (nová verze) | čekající karta se stáhne, Bára dostane, ať zavolá `send_quote` znovu |
 * | nová karta po úpravě | nová karta nad novou verzí, nic nečeká navíc |
 * | nová verze mimo `draft_quote`, pak `send_quote` | nová karta nahradí čekající kartu starší verze |
 * | karta jiné nabídky téhož zákazníka | čekající karta první nabídky zůstane |
 * | verze s odhadem sazby DPH / uplynulá platnost | karta nevznikne; Bára dostane důvod a ať se zeptá na sazbu / platnost |
 * | odeslaná verze | karta nevznikne, Bára dostane důvod |
 * | nabídka neznámá nebo cizí firmy | karta nevznikne, Bára dostane, že nabídku nenajde |
 * | zákaznický rozhovor, Hlídač | nástroj nemá (ToolCatalogTest) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = $job = DocumentDrafts::job($company);
    $this->quote = (string) CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    // Platnost za 30 dní: s uplynulou platností karta nevznikne.
    CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(30), $this->quote]));
    BlindFake::knows($this->quote, 'quote_id z výsledku draft_quote v dřívějším tahu');
    // Řemeslník napíše větu a Bára zavolá nástroje [jméno, vstup]; vrátí výsledky nástrojů [text, chyba].
    $this->call = function (array ...$calls): array {
        $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_send_{$i}"), $calls, array_keys($calls));
        $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Pošli to Novákovi.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->send = fn (?string $quote = null): array => [SendQuoteTool::NAME, ['quote_id' => $quote ?? $this->quote]];
    // Karty odeslání nabídky firmy: stav a verze, ke které karta je. Ve stejné vteřině rozhodne ID (UUIDv7), ne pořadí v tabulce.
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Proposal $card) => [$card->status, data_get($card->payload, 'command.input.expected_version'), $card->requires_signature])->all());
    $this->sent = fn (): bool => Quotes::revision($company, $this->quote)->sent_at !== null;
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('„pošli to“ založí kartu s podpisem nad poslední verzí; Bára dostane text karty a nic neodejde', function (Closure $quote) {
    [[$text, $error]] = ($this->call)(($this->send)($quote($this->quote)));

    expect($error)->toBeFalse()
        ->and($text)->toContain('Řemeslníka se ptáš: „Poslat nabídku na 7 000 Kč (Jan Novák, ')
        ->and(($this->cards)())->toBe([[ProposalStatus::Pending, 1, true]])
        ->and(($this->sent)())->toBeFalse();
})->with([
    'ID' => [fn (string $quote) => $quote],
    'adresa' => [fn (string $quote) => "quotes/{$quote}"],
]);

it('totéž volání znovu nechá stejnou čekající kartu', function () {
    ($this->call)(($this->send)());

    [[$text, $error]] = ($this->call)(($this->send)());

    expect($error)->toBeFalse()
        ->and(($this->cards)())->toBe([[ProposalStatus::Pending, 1, true]]);
});

it('úprava konceptu stáhne čekající kartu a nová karta vznikne nad novou verzí', function () {
    ($this->call)(($this->send)());
    $lines = [['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => 'square_metre', 'unit_price' => 300, 'price_list_item_id' => null, 'vat_code' => null, 'line_key' => 1]];

    [[$edited, $editError]] = ($this->call)([DraftQuoteTool::NAME, ['quote_id' => $this->quote, 'job_id' => null, 'name' => null, 'person_id' => null, 'lines' => $lines, 'valid_days' => null]]);
    $afterEdit = ($this->cards)();
    [[$text, $error]] = ($this->call)(($this->send)());

    expect($editError)->toBeFalse()
        ->and($edited)->toEndWith(QuoteSendCards::STALE_WITHDRAWN)
        ->and($afterEdit)->toBe([[ProposalStatus::Withdrawn, 1, true]])
        ->and($error)->toBeFalse()
        ->and($text)->toContain('„Poslat nabídku na 6 000 Kč')->not->toContain(CommandCards::REPLACED)
        ->and(($this->cards)())->toBe([[ProposalStatus::Withdrawn, 1, true], [ProposalStatus::Pending, 2, true]]);
});

it('nová verze mimo draft_quote: nová karta nahradí čekající kartu téže nabídky', function () {
    ($this->call)(($this->send)());
    Quotes::run($this->scene->company, new EditQuote($this->quote, 1, Quotes::content('Pokládka dlažby')));
    CompanyActions::run($this->scene->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->scene->company->today()->plusDays(30), $this->quote]));

    [[$text, $error]] = ($this->call)(($this->send)());

    expect($error)->toBeFalse()
        ->and($text)->toContain(CommandCards::REPLACED)
        ->and(array_map(fn (array $card) => $card[1], ($this->cards)()))->toBe([1, 2])
        ->and(array_column(($this->cards)(), 0)[1])->toBe(ProposalStatus::Pending)
        ->and(array_column(($this->cards)(), 0)[0])->not->toBe(ProposalStatus::Pending);
});

it('karta jiné nabídky téhož zákazníka čekající kartu nenahradí', function () {
    ($this->call)(($this->send)());
    $other = (string) CompanyActions::run($this->scene->company, new CreateQuote($this->job, Quotes::content('Pokládka dlažby')))->data['quote_id'];
    CompanyActions::run($this->scene->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->scene->company->today()->plusDays(30), $other]));
    BlindFake::knows($other, 'druhá nabídka téhož zákazníka');

    [[$text, $error]] = ($this->call)(($this->send)($other));

    expect($error)->toBeFalse()
        ->and($text)->not->toContain(CommandCards::REPLACED)
        ->and(array_column(($this->cards)(), 0))->toBe([ProposalStatus::Pending, ProposalStatus::Pending]);
});

it('karta, kterou by odeslání odmítlo, nevznikne a Bára dostane důvod', function (Closure $prepare, string $said) {
    $prepare($this->scene->company, $this->quote);

    [[$text, $error]] = ($this->call)(($this->send)());

    expect([$text, $error])->toBe([QuoteSendCards::NOT_PROPOSED.$said, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'odhad sazby DPH' => [function ($company, string $quote) {
        PriceList::vatPayer($company, true);
        $line = new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'standard', 'standard', 'said', vatEstimated: true);
        Quotes::run($company, new EditQuote($quote, 1, new QuoteContent([$line], 'net', '2026-11-05', (string) $company->today()->plusDays(30))));
    }, 'Nabídku nejde odeslat, dokud u každé položky není jasná sazba DPH.'.QuoteSendCards::HINTS['quote_incomplete']],
    'uplynulá platnost' => [fn ($company, string $quote) => CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(-1), $quote])),
        'Platnost nabídky už uplynula.'.QuoteSendCards::HINTS['quote_validity_lapsed']],
    'odeslaná verze' => [fn ($company, string $quote) => Quotes::run($company, SendQuote::direct($quote, 1)), 'Tahle verze už byla odeslána.'],
    'přijatá nabídka' => [function ($company, string $quote) {
        Quotes::run($company, SendQuote::direct($quote, 1));
        Quotes::setState($company, $quote, Quote::ACCEPTED);
    }, 'Přijatou nabídku už poslat znovu nejde. Vícepráce patří do nové nabídky.'.QuoteSendCards::HINTS['quote_closed']],
]);

it('neznámá nebo cizí nabídka: karta nevznikne a Bára dostane, že nabídku nenajde', function (Closure $quote) {
    $id = $quote();
    BlindFake::knows($id, 'nabídka, kterou Bára poslala omylem');

    [[$text, $error]] = ($this->call)(($this->send)($id));

    expect([$text, $error])->toBe([QuoteSendCards::NOT_PROPOSED.QuoteSendCards::NO_QUOTE, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'neznámá' => [fn () => '0190a5a0-0000-7000-8000-000000000001'],
    'cizí firmy' => [fn () => Quotes::create(Companies::create('Svoboda'))],
]);
