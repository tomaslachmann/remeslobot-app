<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\Dossier\DossierAgreements;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\ProposeInvoice\AgreedPaymentTerms;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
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
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Lhůta splatnosti a způsob platby podle dohody u zákazníka (#1876, vzor platnosti nabídky `QuoteValidity`) přes šev
 * tahu s fake modelem a okraje přímým voláním nástroje. Že model z dohody lhůtu vyčte a že zvyk nabídne jako dohodu,
 * měří eval. Firma je neplátce s účtem a údaji pro doklady, zákazník Jan Novák má jednu otevřenou zakázku.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Novák má vždycky 30 dní“ | popis due_days radí nabídnout dohodu (propose_rule); návrh dohody měří eval |
 * | další faktura Novákovi s dohodou, lhůtu ani způsob neřekl | nic se nezapíše; Bára dostane dohody a 14 dní převodem |
 * | totéž, poslední faktura 7 dní hotově | Bára dostane dohody a 7 dní hotově z poslední faktury |
 * | druhé volání s lhůtou podle dohody | karta s ní, bez věty o poslední faktuře |
 * | řekl jen lhůtu, způsob ne, dohoda platí | nic se nezapíše; Bára dostane dohody a jen chybějící způsob |
 * | totéž, poslední faktura hotově | jen chybějící způsob se zdrojem z poslední faktury |
 * | volná dohoda u zakázky nebo pro celou firmu | vrátí se stejně jako dohoda u zákazníka |
 * | koncept bez čekající karty (karta odmítnutá), úprava položek nebo `lines: null`, dohoda platí | nic se nezapíše |
 * | řemeslník u faktury řekl lhůtu i způsob | karta s nimi, dohod se neptá, dohoda se nemění |
 * | dohoda ukončená (`EndRule`) | jako bez dohod: karta 14 dní převodem |
 * | zákazník bez dohody | beze změny proti #1513: karta 14 dní převodem |
 * | čekající karta 30 dní hotově, pak dohoda a úprava položek bez podmínek | dohod se neptá, nová karta drží 30 dní hotově |
 * | `lines: null` bez konceptu, dohoda platí | nic se nezaloží, Bára dostane, ať pošle položky |
 * | `lines: null` nad čekající kartou, dohoda platí | dohod se neptá, karta drží podmínky |
 * | dohoda jiné firmy nebo jiného zákazníka téže firmy | neplatí: karta 14 dní převodem |
 * | dohoda platí od zápisu; výběr se řídí předaným časem tahu, ne hodinami | před zápisem ji `inEffect` nevrátí, po něm ano (mutace review #1877) |
 * | firma jen s výchozími dohodami (`DefaultAgreements`) | nejsou volné: karta 14 dní převodem bez kola navíc (review #1877 S1) |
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
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    $this->customer = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $this->lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1200000, 'price_list_item_id' => null, 'vat_code' => null]];
    $this->input = fn (array $input): array => ['invoice_id' => null, 'version' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $this->lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input];
    // Dohoda řemeslníka u Nováka; vrátí ID verze.
    $this->agree = fn (string $sentence = 'Novák má splatnost vždycky 30 dní.'): string => Rules::id(Rules::agree($company, 'free', 'person', $this->customer, $sentence));
    // Bára zavolá nástroj v tahu řemeslníka; vrátí výsledek nástroje [text, chyba].
    $this->call = function (array $input): array {
        $model = FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, ($this->input)($input), id: 'call_agreed'), Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj práci.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        $result = ReplyTurns::results($model)[0];

        return [InvoiceDraftText::of($result[0]), $result[1]];
    };
    // Přímé volání nástroje v novém tahu: co se zapsalo, je vidět bez událostí tahu samého.
    $this->direct = function (array $input) use ($company): ToolOutcome {
        $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
        $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId));
        $outcome = app(ProposeInvoiceTool::class)->run(new ToolCall('call_direct', ProposeInvoiceTool::NAME, (string) json_encode(($this->input)($input))), $run);
        Turns::drainEvents();

        return InvoiceDraftText::outcome($outcome);
    };
    // Karty faktury: stav, způsob platby a lhůta.
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(function (object $card): array {
            $input = json_decode($card->payload, true)['command']['input'];

            return [$card->status, $input['payment_method'], $input['due_days']];
        })->all());
    // Co nástroj zapisuje: koncepty, položky, karty a události.
    $this->written = fn (): array => CompanyContext::run($company->id, fn () => [
        Document::query()->where('state', Document::DRAFT)->count(),
        DB::table('document_lines')->count(),
        DB::table('proposals')->count(),
        DB::table('domain_events')->count(),
    ]);
    $this->issued = fn (string $job, PaymentMethod $method, int $days): string => tap(DocumentDrafts::create($company, job: $job), fn (string $id) => Issuing::run($company, Issuing::action($company, Issuing::draft($company, [Issuing::freeRow()], $id), payment: Issuing::terms($company, $method, $days))));
    $this->more = fn (): array => [...$this->lines, ['name' => 'Doprava', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 50000, 'price_list_item_id' => null, 'vat_code' => null]];
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('popis lhůty radí zvyk zákazníka nabídnout jako dohodu', function () {
    $schema = json_decode(app(ProposeInvoiceTool::class)->definition()->parametersSchema, true);

    expect($schema['properties']['due_days']['description'])->toEndWith('nabídni mu dohodu (propose_rule).');
});

it('dohoda platí a podmínky neřekl: nic se nezapíše, Bára dostane dohody a hodnoty, které by kód doplnil', function (Closure $before, array $input, string $fallback) {
    ($this->agree)();
    $before($this);
    Turns::drainEvents();
    $written = ($this->written)();

    $outcome = ($this->direct)($input);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith(sprintf(AgreedPaymentTerms::FROM_AGREEMENTS, $fallback)."\n\n".DossierAgreements::HEADING)
        ->and($outcome->text)->toContain('Novák má splatnost vždycky 30 dní.')
        ->and(($this->written)())->toBe($written);
})->with([
    'zákazník fakturu nemá' => [fn () => null, [], 'due_days 14, payment_method cashless'],
    'poslední faktura 7 dní hotově' => [fn ($test) => ($test->issued)(Jobs::create($test->scene->company, $test->customer, 'Plot'), PaymentMethod::Cash, 7), [], 'due_days 7, payment_method cash'.AgreedPaymentTerms::LAST_INVOICE],
    'řekl jen lhůtu' => [fn () => null, ['due_days' => 10], 'payment_method cashless'],
    'řekl jen způsob' => [fn () => null, ['payment_method' => 'cash'], 'due_days 14'],
    'poslední faktura hotově, řekl jen lhůtu' => [fn ($test) => ($test->issued)(Jobs::create($test->scene->company, $test->customer, 'Plot'), PaymentMethod::Cash, 7), ['due_days' => 10], 'payment_method cash'.AgreedPaymentTerms::LAST_INVOICE],
]);

it('volná dohoda u zakázky i pro celou firmu se vrátí jako dohoda u zákazníka', function (string $scope, Closure $scopeId) {
    Rules::id(Rules::agree($this->scene->company, 'free', $scope, $scopeId($this), 'Splatnost vždycky 21 dní.'));

    $outcome = ($this->direct)([]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toStartWith(sprintf(AgreedPaymentTerms::FROM_AGREEMENTS, 'due_days 14, payment_method cashless'))
        ->and($outcome->text)->toContain('Splatnost vždycky 21 dní.')
        ->and(($this->cards)())->toBe([]);
})->with([
    'zakázka' => ['job', fn ($test) => $test->job],
    'firma' => ['company', fn () => null],
]);

it('koncept bez čekající karty: s dohodou úprava položek ani lines null nic nezapíše', function (Closure $input) {
    $card = ($this->direct)([]);
    Appointments::ok(Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card->proposalId, ['decision' => 'decline']));
    Turns::drainEvents();
    ($this->agree)();
    $written = ($this->written)();
    $lines = CompanyContext::run($this->scene->company->id, fn () => DB::table('document_lines')->orderBy('position')->pluck('name')->all());

    $outcome = ($this->direct)($input($this));

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain('Novák má splatnost vždycky 30 dní.')
        ->and(($this->written)())->toBe($written)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('document_lines')->orderBy('position')->pluck('name')->all()))->toBe($lines)
        ->and(array_column(($this->cards)(), 0))->toBe(['answered']);
})->with([
    'úprava položek' => [fn ($test) => ['lines' => ($test->more)()]],
    'lines null' => [fn () => ['lines' => null]],
]);

it('dohoda platí: Bára ji dostane, druhým voláním pošle lhůtu podle ní a karta vznikne bez věty o poslední faktuře', function () {
    ($this->agree)();
    ($this->issued)(Jobs::create($this->scene->company, $this->customer, 'Plot'), PaymentMethod::Cash, 7);

    [$asked, $askError] = ($this->call)([]);
    [$proposed, $error] = ($this->call)(['due_days' => 30, 'payment_method' => 'cash']);

    expect($askError)->toBeTrue()
        ->and($asked)->toContain('Novák má splatnost vždycky 30 dní.')
        ->and($error)->toBeFalse()
        ->and($proposed)->not->toContain('poslední faktury')
        ->and(($this->cards)())->toBe([['pending', 'cash', 30]]);
});

it('řečená lhůta i způsob platí bez ptaní na dohodu a dohoda se nemění', function () {
    $agreement = ($this->agree)();

    $outcome = ($this->direct)(['due_days' => 7, 'payment_method' => 'cashless']);

    expect($outcome->isError)->toBeFalse()
        ->and(($this->cards)())->toBe([['pending', 'cashless', 7]])
        ->and(Rules::version($this->scene->company, $agreement)->valid_until)->toBeNull();
});

it('bez platné dohody beze změny proti #1513: karta 14 dní převodem', function (Closure $before) {
    $before($this);

    $outcome = ($this->direct)([]);

    expect($outcome->isError)->toBeFalse()
        ->and(($this->cards)())->toBe([['pending', 'cashless', 14]]);
})->with([
    'zákazník bez dohody' => [fn () => null],
    'dohoda ukončená' => [fn ($test) => Appointments::ok(CompanyActions::run($test->scene->company, new EndRule(($test->agree)()), actor: Rules::tradesman($test->scene->company)))],
    'dohoda jiné firmy' => [fn () => Rules::id(Rules::agree(Companies::create('Svoboda'), 'free', 'company', null, 'Splatnost vždycky 30 dní.'))],
    'dohoda jiného zákazníka' => [fn ($test) => Rules::id(Rules::agree($test->scene->company, 'free', 'person', People::create($test->scene->company, 'Petr Dvořák', '777000222'), 'Dvořák má splatnost vždycky 30 dní.'))],
    'jen výchozí dohody firmy' => [function ($test) {
        foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
            Rules::id(CompanyActions::run($test->scene->company, $agreement, actor: Rules::tradesman($test->scene->company)));
        }
    }],
]);

it('čekající karta drží své podmínky: dohoda uzavřená po ní se u úpravy položek neptá', function (Closure $input) {
    ($this->direct)(['due_days' => 30, 'payment_method' => 'cash']);
    ($this->agree)('Novák má splatnost vždycky 60 dní.');

    $outcome = ($this->direct)($input($this));

    expect($outcome->isError)->toBeFalse()
        ->and(($this->cards)())->toBe([['withdrawn', 'cash', 30], ['pending', 'cash', 30]]);
})->with([
    'úprava položek' => [fn ($test) => ['lines' => ($test->more)()]],
    // Změní se jen účet; lhůta a způsob zůstanou z karty.
    'lines null s jiným účtem' => [function ($test) {
        $second = Issuing::bankAccount($test->scene->company, Issuing::OTHER_IBAN, default: false);
        BlindFake::knows($second, 'druhý účet firmy; Bára ho má z list_bank_accounts, test ten krok vynechává');

        return ['lines' => null, 'bank_account_id' => $second];
    }],
]);

it('lines null bez konceptu: Bára dostane, ať pošle položky, dřív než dohody', function () {
    ($this->agree)();

    $outcome = ($this->direct)(['lines' => null]);

    expect([$outcome->text, $outcome->isError])->toBe([ProposeInvoiceTool::LINES_REQUIRED, true]);
});

it('výběr dohod se řídí předaným časem tahu, ne hodinami', function () {
    $id = ($this->agree)();
    $inEffect = fn (CarbonImmutable $at): array => CompanyContext::run($this->scene->company->id, fn () => array_map(
        fn ($rule) => $rule->versionId,
        app(DossierAgreements::class)->inEffect(RuleTarget::forCustomer(Person::query()->findOrFail($this->customer), $this->job), $at),
    ));

    expect($inEffect(CarbonImmutable::now()->subDays(2)))->toBe([])
        ->and($inEffect(CarbonImmutable::now()->addDays(2)))->toBe([$id]);
});
