<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Outcome;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\AcceptQuote;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Karta „Stáhnout nabídku?“ (#1541): odeslanou nabídku stáhne až souhlas řemeslníka, bez podpisu. Exekutor návrhů je
 * konzument logu, proto se skutečným commitem. Nabídka z `Quotes::create()`: Jan Novák, 20 m² vinylu po 350 Kč
 * u neplátce (7 000 Kč), odeslaná (verze agregátu 2).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta nad odeslanou nabídkou | text „Stáhnout nabídku na 7 000 Kč (Jan Novák, …)? …“, bez podpisu; do souhlasu se nic nestáhne |
 * | koncept s jinou částkou nad odeslanou verzí | karta řekne částku odeslané verze (tu zákazník viděl) |
 * | odeslaná verze bez částky, o které jde říct pravdu | „Stáhnout nabídku (Jan Novák, …)? …“ bez částky |
 * | souhlas | nabídka `withdrawn`, deník `quote.withdrawn`; věta souhlasu řekne částku a že ji zákazník nepřijme; zákazníkovi nic neodejde |
 * | odmítnutí karty | nabídka dál čeká na zákazníka |
 * | zákazník nabídku mezi kartou a souhlasem přijme (skutečné přijetí verzi posune) | nic se nestáhne, návrh `failed`, „Schváleno, ale nešlo to: Přijatou nabídku už stáhnout nejde.“ |
 * | nová verze mezi kartou a souhlasem | nic se nestáhne, návrh `failed`, „Schváleno, ale nešlo to: mezitím se to změnilo.“ |
 * | koncept, přijatá, odmítnutá, už stažená, jiná verze, cizí nabídka, pole navíc, verze textem, místnost jiného zákazníka | karta nevznikne s kódem odmítnutí |
 * | text, který neříká vstup | karta nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    // Platnost za 30 dní, ať odeslanou nabídku zákazník ještě smí přijmout.
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->company->today()->plusDays(30), $this->quote]));
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    $this->room = Proposals::room($this->company);
    $this->input = fn (array $input = []): array => ['type' => WithdrawQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 2, ...$input]];
    $this->card = fn (): string => Proposals::approval($this->company, $this->room, ($this->input)(), text: null);
    $this->answer = function (string $proposal, string $decision = 'approve'): void {
        Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, ['decision' => $decision]);
        app(EventConsumers::class)->run();
    };
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->state = fn (): string => Quotes::load($this->company, $this->quote)->state;
    // Zákazník přijme odeslanou verzi přes odkaz do portálu zakázky, jako v portálu (verze agregátu se posune).
    $this->accept = function (): void {
        $job = Quotes::load($this->company, $this->quote)->job_id;
        $links = app(PortalLinks::class);
        $token = $links->issue(Rules::tradesman($this->company), $job, CompanyContext::run($this->company->id, fn () => JobCustomer::of($job)));
        $customer = CompanyContext::run($this->company->id, fn () => $links->actor($links->open($token) ?? throw new LogicException('Odkaz neplatí.')));
        expect(app(Actions::class)->run($customer, new AcceptQuote($this->quote, Quotes::revision($this->company, $this->quote)->id))->ok())->toBeTrue();
    };
});

it('karta nic nestáhne; souhlas nabídku stáhne, zapíše událost a zákazníkovi nic nepošle', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $raised = Proposals::load($company, $proposal);

    expect($raised->requires_signature)->toBeFalse()
        ->and($raised->payload['text'] ?? null)->toBe('Stáhnout nabídku na 7 000 Kč (Jan Novák, +420 777 123 456)? Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.')
        ->and(($this->state)())->toBe(Quote::SENT);

    ($this->answer)($proposal);

    expect(($this->state)())->toBe(Quote::WITHDRAWN)
        ->and(CompanyActions::events($company, 'quote.withdrawn'))->toHaveCount(1)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Nabídka na 7 000 Kč (Jan Novák, +420 777 123 456) je stažená, zákazník ji už nepřijme.')
        ->and(Outbound::outgoing($company, $this->room))->toBe([]);
});

it('odmítnutá karta nabídku nestáhne', function () {
    $proposal = ($this->card)();

    ($this->answer)($proposal, 'decline');

    expect(($this->state)())->toBe(Quote::SENT)
        ->and(CompanyActions::events($this->company, 'quote.withdrawn'))->toBe([]);
});

it('zákazník nabídku mezi kartou a souhlasem přijme: nic se nestáhne a řemeslník dostane důvod', function () {
    $proposal = ($this->card)();
    ($this->accept)();

    ($this->answer)($proposal);

    expect(($this->state)())->toBe(Quote::ACCEPTED)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Přijatou nabídku už stáhnout nejde.');
});

it('nová verze mezi kartou a souhlasem: souhlas ke staré verzi nic nestáhne a návrh skončí failed', function () {
    $proposal = ($this->card)();
    Quotes::run($this->company, new EditQuote($this->quote, 2, Quotes::content('Pokládka dlažby')));

    ($this->answer)($proposal);

    expect(($this->state)())->toBe(Quote::SENT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('koncept s jinou částkou nad odeslanou verzí: karta řekne částku, kterou zákazník dostal', function () {
    $line = new QuoteLine('Pokládka dlažby', '10.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said');
    expect(Quotes::run($this->company, new EditQuote($this->quote, 2, new QuoteContent([$line], 'net', '2026-11-05', '2026-12-05')))->ok())->toBeTrue();

    $proposal = Proposals::approval($this->company, $this->room, ($this->input)(['expected_version' => 3]), text: null);

    expect(Proposals::load($this->company, $proposal)->payload['text'] ?? null)
        ->toBe('Stáhnout nabídku na 7 000 Kč (Jan Novák, +420 777 123 456)? Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.');
});

it('odeslaná verze bez částky, o které jde říct pravdu: karta částku neřekne', function () {
    $company = $this->company;
    $quote = (string) CompanyActions::run($company, new CreateQuote(Quotes::load($company, $this->quote)->job_id, Quotes::content()))->data['quote_id'];
    CompanyActions::run($company, new RunStatement("update quote_revisions set totals = totals - 'payable' where quote_id = ?", [$quote]));
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    $proposal = Proposals::approval($company, $this->room, ($this->input)(['quote_id' => $quote]), text: null);

    expect(Proposals::load($company, $proposal)->payload['text'] ?? null)
        ->toBe('Stáhnout nabídku (Jan Novák, +420 777 123 456)? Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.');
});

it('neproveditelná karta nevznikne', function (Closure $prepare, string $code) {
    $company = $this->company;
    $command = ($this->input)($prepare($company, $this->quote));

    $result = Proposals::raise($company, 'approval', ['command' => $command], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn () => ['channel' => 'sms'], 'invalid_payload'],
    'verze textem' => [fn () => ['expected_version' => '2'], 'invalid_payload'],
    'cizí nabídka' => [function () {
        $other = Companies::create('Svoboda');
        $id = Quotes::create($other);
        Quotes::run($other, SendQuote::direct($id, 1));

        return ['quote_id' => $id];
    }, 'invalid_payload'],
    'jiná verze' => [fn () => ['expected_version' => 1], 'stale_version'],
    'jen koncept' => [fn ($company, string $quote) => [
        'quote_id' => CompanyActions::run($company, new CreateQuote(Quotes::load($company, $quote)->job_id, Quotes::content('Pokládka dlažby')))->data['quote_id'],
        'expected_version' => 1,
    ], WithdrawQuote::NOT_SENT],
    'přijatá' => [function ($company, string $quote) {
        Quotes::setState($company, $quote, Quote::ACCEPTED);

        return [];
    }, 'quote_closed'],
    'odmítnutá' => [function ($company, string $quote) {
        Quotes::setState($company, $quote, Quote::DECLINED);

        return [];
    }, WithdrawQuote::NOT_SENT],
    'už stažená' => [function ($company, string $quote) {
        Quotes::run($company, new WithdrawQuote($quote, 2));

        return ['expected_version' => 3];
    }, WithdrawQuote::NOT_SENT],
    'nabídka jiného zákazníka, než je místnost karty' => [function ($company) {
        $id = Quotes::create($company, '777123457');
        Quotes::run($company, SendQuote::direct($id, 1));

        return ['quote_id' => $id];
    }, 'invalid_payload'],
]);

it('karta s textem, který neodpovídá vstupu, nevznikne', function () {
    $text = 'Stáhnout nabídku na 700 Kč (Jan Novák, +420 777 123 456)? Zákazník ji pak už nepřijme a žádnou zprávu o tom ode mě nedostane.';

    $result = Proposals::raise($this->company, 'approval', ['text' => $text, 'command' => ($this->input)()], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('příkaz karty je v registru pod svým jménem a podpis nežádá', function () {
    expect(app(WithdrawQuoteCommand::class)->name())->toBe('withdraw_quote')
        ->and(app(WithdrawQuoteCommand::class)->requiresSignature())->toBeFalse()
        ->and(app(WithdrawQuoteCommand::class)->kindLabel())->toBe('stažení nabídky');
});
