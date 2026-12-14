<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidPaymentTerms;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\InvoiceDraftText;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\PriceList;
use Tests\Support\Proposals;

/*
 * Lhůta splatnosti, způsob platby a účet v `propose_invoice` (#1513, nástroj na entitu: zakladatel 9. 12. 2026 „Nástroj
 * na entitu (Doporučeno)“) přes šev tahu s fake modelem a okraje přímým voláním nástroje (mimo bránu, která meze
 * schématu hlídá taky). Že model lhůtu z věty nebo z paměti pozná, měří eval. Firma je neplátce s údaji pro doklady,
 * zákazník Jan Novák má jednu otevřenou zakázku, položka je práce paušálem 12 000 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník řekl 30 dní | karta 30 dní převodem, žádná věta o zdroji |
 * | nic neřekl, zákazník fakturu nemá | 14 dní převodem |
 * | nic neřekl, poslední faktura zákazníka (i na jinou zakázku) 7 dní hotově, po ní dobropis a novější koncept | karta 7 dní hotově, Bára dostane, že obojí je z poslední faktury |
 * | nic neřekl, poslední faktura zní na zákazníka bez zakázky, 7 dní hotově | karta 7 dní hotově z ní (#1879) |
 * | řekl jen lhůtu, poslední faktura hotově | lhůta z věty, způsob z faktury; věta jmenuje jen způsob |
 * | poslední faktura 7 dní hotově, čekající karta 30 dní převodem, úprava položek | 30 dní převodem, žádná věta o zdroji |
 * | čekající karta hotově s druhým účtem, řekl převod nebo výchozí účet | řečené přebije kartu, zbytek z karty |
 * | čekající karta s druhým účtem, úprava položek | účet karty zůstane |
 * | obnovený tah po kartě 30 dní hotově | žádná druhá karta, tatáž karta i text |
 * | souhlas s kartou 30 dní | splatnost = den vystavení + 30 |
 * | firma bez účtu, čekající karta hotově, `lines: null` s převodem | nová karta nevznikne, stará se stáhne; Bára to dostane i s radou poslat cash |
 * | hotově, firma bez účtu | karta hotově bez důvodu vystavení |
 * | 0 dní | karta 0 dní |
 * | 400 dní / -1 | `invalid_due_term`, nic se nezapíše |
 * | účet jiné firmy, neznámé UUID, ne-UUID | Bára dostane, ať vezme účet z list_bank_accounts; nic se nezapíše |
 * | odebraný účet | `bank_account_removed`, nic se nezapíše |
 * | zvolený účet firmy | karta ho nese |
 * | `lines: null` bez konceptu | nic se nezaloží, Bára dostane, ať pošle položky |
 * | `lines: null` nad čekajícím konceptem s novou lhůtou | položky ani verze se nezmění, nová karta nahradí starou |
 * | úprava položek bez podmínek po kartě s 30 dny | nová karta drží 30 dní |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    $this->job = DocumentDrafts::job($company);
    $this->customer = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $this->lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null]];
    $this->input = fn (array $input): array => ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
    // Bára zavolá nástroj v tahu řemeslníka; vrátí výsledek nástroje [text, chyba].
    $this->call = function (array $input): array {
        $model = FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, ($this->input)($input), id: 'call_terms'), Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj práci.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        $result = ReplyTurns::results($model)[0];

        return [InvoiceDraftText::of($result[0]), $result[1]];
    };
    // Běh nástroje v novém tahu; týž běh podruhé je obnovený tah.
    $this->run = function () use ($company): ToolRun {
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

        return new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId));
    };
    // Přímé volání nástroje mimo bránu: okraje, které by brána odmítla schématem, musí odmítnout i kód.
    $this->direct = function (array $input, ?ToolRun $run = null): ToolOutcome {
        $outcome = app(ProposeInvoiceTool::class)->run(new ToolCall('call_direct', ProposeInvoiceTool::NAME, (string) json_encode(($this->input)($input))), $run ?? ($this->run)());
        Turns::drainEvents();

        return InvoiceDraftText::outcome($outcome);
    };
    // Karty faktury: stav a platební podmínky.
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(function (object $card): array {
            $input = json_decode($card->payload, true)['command']['input'];

            return [$card->status, $input['payment_method'], $input['due_days'], $input['bank_account_id'], $input['preview']['blockers']];
        })->all());
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->get(['version'])->map(fn (Document $draft) => $draft->version)->all());
    // Vystavená faktura zákazníka na zakázku `$job` se zvolenými podmínkami.
    $this->issued = fn (string $job, PaymentMethod $method, int $days): string => tap(DocumentDrafts::create($company, job: $job), fn (string $id) => Issuing::run($company, Issuing::action($company, Issuing::draft($company, [Issuing::freeRow()], $id), payment: Issuing::terms($company, $method, $days))));
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('řečená lhůta platí, bez ní 14 dní převodem', function (array $input, array $card) {
    Issuing::bankAccount($this->scene->company);

    [$result, $error] = ($this->call)($input);

    expect($error)->toBeFalse()
        ->and($result)->not->toContain('poslední faktury')
        ->and(($this->cards)())->toBe([['pending', ...$card, null, []]]);
})->with([
    'řekl 30 dní' => [['due_days' => 30], ['cashless', 30]],
    'nic neřekl' => [[], ['cashless', 14]],
    '0 dní' => [['due_days' => 0], ['cashless', 0]],
    '365 dní, horní mez' => [['due_days' => 365], ['cashless', 365]],
]);

it('nic neřekl: podmínky z poslední faktury zákazníka i na jinou zakázku, dobropis se nepočítá', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    ($this->issued)($this->job, PaymentMethod::Cashless, 21);
    $fence = Jobs::create($company, $this->customer, 'Plot');
    $last = ($this->issued)($fence, PaymentMethod::Cash, 7);
    expect(CreditNotes::issue($company, $last, [CreditNotes::quantity(1, '1')], -140000)->ok())->toBeTrue();
    // Novější koncept faktury zákazníka se nepočítá: bere se vystavená faktura.
    DocumentDrafts::create($company, job: $fence);

    [$result, $error] = ($this->call)([]);

    expect($error)->toBeFalse()
        ->and($result)->toEndWith(sprintf(SaidPaymentTerms::FROM_LAST_INVOICE, 'due_days 7, payment_method cash'))
        ->and(($this->cards)())->toBe([['pending', 'cash', 7, null, []]]);
});

it('nic neřekl: podmínky z poslední faktury na zákazníka bez zakázky (#1879)', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    ($this->issued)($this->job, PaymentMethod::Cashless, 21);
    $own = ($this->issued)(Jobs::create($company, $this->customer, 'Plot'), PaymentMethod::Cash, 7);
    PersonDocuments::move($company, $own, $this->customer);

    [$result, $error] = ($this->call)([]);

    expect($error)->toBeFalse()
        ->and($result)->toEndWith(sprintf(SaidPaymentTerms::FROM_LAST_INVOICE, 'due_days 7, payment_method cash'))
        ->and(($this->cards)())->toBe([['pending', 'cash', 7, null, []]]);
});

it('řečená lhůta přebije fakturu, nevyřčený způsob platby se z ní vezme a věta jmenuje jen ten', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->issued)($this->job, PaymentMethod::Cash, 7);

    [$result] = ($this->call)(['due_days' => 30]);

    expect($result)->toEndWith(sprintf(SaidPaymentTerms::FROM_LAST_INVOICE, 'payment_method cash'))
        ->and(($this->cards)())->toBe([['pending', 'cash', 30, null, []]]);
});

it('hotově vznikne karta i u firmy bez účtu', function () {
    [, $error] = ($this->call)(['payment_method' => 'cash']);

    expect($error)->toBeFalse()->and(($this->cards)())->toBe([['pending', 'cash', 14, null, []]]);
});

it('zvolený účet firmy karta nese', function () {
    Issuing::bankAccount($this->scene->company);
    $second = Issuing::bankAccount($this->scene->company, Issuing::OTHER_IBAN, default: false);
    BlindFake::knows($second, 'druhý účet firmy; Bára ho má z list_bank_accounts, test ten krok vynechává');

    [, $error] = ($this->call)(['bank_account_id' => $second]);

    expect($error)->toBeFalse()->and(($this->cards)())->toBe([['pending', 'cashless', 14, $second, []]]);
});

it('podmínky mimo meze nebo cizí účet: nic se nezapíše a Bára dostane důvod', function (Closure $input, string $said) {
    Issuing::bankAccount($this->scene->company);

    $outcome = ($this->direct)($input($this->scene->company));

    expect([$outcome->text, $outcome->isError])->toBe([InvoiceJob::NOT_PROPOSED.$said, true])
        ->and(($this->drafts)())->toBe([])
        ->and(($this->cards)())->toBe([]);
})->with([
    '366 dní, těsně nad mezí' => [fn () => ['due_days' => 366], 'Lhůta splatnosti musí být 0 až 365 dní.'],
    '400 dní' => [fn () => ['due_days' => 400], 'Lhůta splatnosti musí být 0 až 365 dní.'],
    'záporná lhůta' => [fn () => ['due_days' => -1], 'Lhůta splatnosti musí být 0 až 365 dní.'],
    'účet jiné firmy' => [fn () => ['bank_account_id' => Issuing::bankAccount(Companies::create('Svoboda'))], SaidPaymentTerms::UNKNOWN_ACCOUNT],
    'neznámé UUID' => [fn () => ['bank_account_id' => (string) Str::uuid7()], SaidPaymentTerms::UNKNOWN_ACCOUNT],
    'ne-UUID' => [fn () => ['bank_account_id' => 'hlavní účet'], SaidPaymentTerms::UNKNOWN_ACCOUNT],
    'odebraný účet' => [function ($company) {
        $removed = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
        CompanyActions::run($company, new RunStatement('update company_bank_accounts set removed_at = now() where id = ?', [$removed]));

        return ['bank_account_id' => $removed];
    }, 'Tenhle bankovní účet firma odebrala. Vyber jiný účet.'],
]);

it('lines null bez konceptu nic nezaloží a Bára dostane, ať pošle položky', function () {
    $outcome = ($this->direct)(['lines' => null, 'due_days' => 30]);

    expect([$outcome->text, $outcome->isError])->toBe([ProposeInvoiceTool::LINES_REQUIRED, true])
        ->and(($this->drafts)())->toBe([]);
});

it('lines null nad čekajícím konceptem změní jen lhůtu: položky ani verze se nezmění, nová karta nahradí starou', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)([]);

    [, $error] = ($this->call)(['lines' => null, 'due_days' => 30]);

    expect($error)->toBeFalse()
        ->and(($this->drafts)())->toBe([2])
        ->and(array_map(fn (array $card) => array_slice($card, 0, 3), ($this->cards)()))->toBe([['withdrawn', 'cashless', 14], ['pending', 'cashless', 30]]);
});

it('úprava položek bez podmínek drží podmínky čekající karty', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->call)(['due_days' => 30, 'payment_method' => 'cash']);

    ($this->call)(['lines' => [...$this->lines, ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 50000, 'price_list_item_id' => null, 'vat_code' => null]]]);

    expect(array_map(fn (array $card) => array_slice($card, 0, 3), ($this->cards)()))->toBe([['withdrawn', 'cash', 30], ['pending', 'cash', 30]]);
});

it('čekající karta má přednost před poslední fakturou: úprava položek drží 30 dní převodem bez věty o zdroji', function () {
    Issuing::bankAccount($this->scene->company);
    ($this->issued)(Jobs::create($this->scene->company, $this->customer, 'Plot'), PaymentMethod::Cash, 7);
    ($this->call)(['due_days' => 30, 'payment_method' => 'cashless']);

    [$result, $error] = ($this->call)(['lines' => [...$this->lines, ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 50000, 'price_list_item_id' => null, 'vat_code' => null]]]);

    expect($error)->toBeFalse()
        ->and($result)->not->toContain('poslední faktury')
        ->and(array_map(fn (array $card) => array_slice($card, 0, 3), ($this->cards)()))->toBe([['withdrawn', 'cashless', 30], ['pending', 'cashless', 30]]);
});

it('řečený způsob platby nebo účet přebije čekající kartu, zbytek zůstane z karty', function (Closure $said, Closure $expected) {
    $company = $this->scene->company;
    $default = Issuing::bankAccount($company);
    $second = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
    BlindFake::knows($second, 'druhý účet firmy; Bára ho má z list_bank_accounts, test ten krok vynechává');
    BlindFake::knows($default, 'výchozí účet firmy; Bára ho má z list_bank_accounts, test ten krok vynechává');
    ($this->call)(['due_days' => 30, 'payment_method' => 'cash', 'bank_account_id' => $second]);

    [, $error] = ($this->call)(['lines' => null, ...$said($default)]);

    expect($error)->toBeFalse()
        ->and(array_map(fn (array $card) => array_slice($card, 0, 4), ($this->cards)()))->toBe([['withdrawn', 'cash', 30, $second], ['pending', ...$expected($default, $second)]]);
})->with([
    'převodem' => [fn () => ['payment_method' => 'cashless'], fn ($default, $second) => ['cashless', 30, $second]],
    'výchozí účet' => [fn ($default) => ['bank_account_id' => $default], fn ($default) => ['cash', 30, $default]],
]);

it('úprava položek bez podmínek nechá účet čekající karty', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    $second = Issuing::bankAccount($company, Issuing::OTHER_IBAN, default: false);
    BlindFake::knows($second, 'druhý účet firmy; Bára ho má z list_bank_accounts, test ten krok vynechává');
    ($this->call)(['bank_account_id' => $second]);

    ($this->call)(['lines' => [...$this->lines, ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 50000, 'price_list_item_id' => null, 'vat_code' => null]]]);

    expect(array_map(fn (array $card) => array_slice($card, 0, 4), ($this->cards)()))->toBe([['withdrawn', 'cashless', 14, $second], ['pending', 'cashless', 14, $second]]);
});

it('obnovený tah po kartě 30 dní hotově vezme podmínky z karty a druhou kartu nezaloží', function () {
    Issuing::bankAccount($this->scene->company);
    $run = ($this->run)();
    $first = ($this->direct)(['due_days' => 30, 'payment_method' => 'cash'], $run);

    $again = ($this->direct)([], $run);

    expect([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId])
        ->and(array_map(fn (array $card) => array_slice($card, 0, 3), ($this->cards)()))->toBe([['pending', 'cash', 30]]);
});

it('souhlas s kartou 30 dní vystaví fakturu se splatností den vystavení plus 30 dní', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    $outcome = ($this->direct)(['due_days' => 30]);

    $hash = Proposals::load($company, (string) $outcome->proposalId)->payload_hash;
    Proposals::answer($company, $this->scene->workerId, (string) $outcome->proposalId, ['decision' => 'approve'], new DeviceSignature($hash, Issuing::SIGNED));
    Turns::drainEvents();
    $issued = CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::ISSUED)->sole());

    expect([$issued->payment_method, $issued->due_date])->toBe(['cashless', (string) LocalDate::fromString((string) $issued->issue_date)->plusDays(30)]);
});

it('firma bez účtu: lines null s převodem kartu nezaloží a čekající hotovostní kartu stáhne; Bára to dostane i s radou', function () {
    ($this->call)(['payment_method' => 'cash']);

    [$result, $error] = ($this->call)(['lines' => null, 'payment_method' => 'cashless']);

    expect($error)->toBeFalse()
        ->and($result)->toContain(InvoiceCards::WITHDRAWN)
        ->and($result)->toContain(InvoiceCards::REMEDIES[PaymentTerms::BANK_ACCOUNT_REQUIRED])
        ->and(array_map(fn (array $card) => array_slice($card, 0, 3), ($this->cards)()))->toBe([['withdrawn', 'cash', 14]]);
});
