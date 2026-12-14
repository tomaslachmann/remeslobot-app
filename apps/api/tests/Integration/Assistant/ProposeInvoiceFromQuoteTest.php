<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\QuoteInvoice;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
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
use Tests\Support\PriceList;
use Tests\Support\Quotes;

/*
 * Koncept faktury z přijaté nabídky (#1539, UC-7 story #47) přes šev tahu s fake modelem: Bára zavolá `propose_invoice`
 * s `quote_id` a bez položek; kód vezme zakázku nabídky a položky verze, kterou zákazník přijal, zapíše je do konceptu
 * (`ReviseInvoiceDraft`) a založí kartu k vystavení (#1160). Že Bára fakturu z nabídky po dokončení nabídne, měří eval
 * (#281). Firma je neplátce s účtem a údaji pro doklady; zakázka Koupelna Nováková je hotová a nabídka na ni má vinyl
 * z ceníku 20 m² po 300 Kč a práci paušálem 12 000 Kč; ceník má dnes vinyl za 350 Kč/m².
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přijatá nabídka, hotová zakázka bez dokladu | koncept z položek verze, karta s částkou 18 000 Kč z kódu; Bára dostane, že položky jsou z přijaté nabídky |
 * | položka ceníku, jejíž cena se mezitím změnila | koncept drží cenu z verze (300 Kč), původ i odkaz do ceníku |
 * | čekající koncept téže zakázky | použije se, položky nahradí položky nabídky; koncept je jeden |
 * | nabídka odeslaná, ale nepřijatá | nic se nezaloží; Bára dostane důvod a že fakturu jde poslat s položkami |
 * | `quote_id` spolu s `lines` / `invoice_id` / `without_job` | nic se nezaloží; Bára dostane, ať pošle jen `quote_id` |
 * | `quote_id` se zakázkou jiného zákazníka v `job_id` | nic se nezaloží; nesoulad |
 * | firma od nabídky změnila základ ceny (bez DPH → s DPH) | nic se nezaloží; ceny se nepřevezmou ani nepřepočítají |
 * | nabídka cizí firmy | nic nevidí, nic nezaloží |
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
    CompanyActions::run($company, new RunStatement("update jobs set status = 'completed' where id = ?", [$this->job]));
    $this->vinyl = PriceList::confirmedItem($company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má ze složky hotové zakázky nebo z hledání');
    // Nabídka z dřívější ceny vinylu; přijetí zákazníkem testuje `QuoteAcceptanceTest`, tady stav přímo.
    $this->quote = fn (string $job, bool $accepted = true): string => tap(CompanyActions::run($company, new CreateQuote($job, new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 30000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $this->vinyl),
        new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'non_payer', null, 'said'),
    ], 'net', '2026-11-05', null)))->data['quote_id'], function (string $quote) use ($company, $accepted) {
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        $accepted && Quotes::setState($company, $quote, Quote::ACCEPTED);
        BlindFake::knows($quote, 'nabídka z přípravy testu; Bára ji má ze složky hotové zakázky (finished_job) nebo z get_job_details');
    });
    // Řemeslník napíše větu a Bára zavolá nástroj se vstupem; vrátí výsledek nástroje [text, chyba].
    $this->call = function (array $input): array {
        $model = FakeModel::swap([Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => null, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => null, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null, ...$input]), Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi fakturuj podle nabídky.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        [[$text, $error]] = ReplyTurns::results($model);

        return [InvoiceDraftText::of($text), $error];
    };
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => [$card->status, json_decode($card->payload, true)['command']['input']['payable']])->all());
    // Koncepty faktur firmy: zakázka a položky (název, množství, jednotka, cena, původ, odkaz do ceníku).
    $this->drafts = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->orderBy('created_at')->get()
        ->map(fn (Document $draft) => [$draft->job_id, DB::table('document_lines')->where('document_id', $draft->id)->orderBy('position')->get(['name', 'quantity', 'unit', 'unit_price', 'origin', 'price_list_item_id'])->map(fn (object $line) => array_values((array) $line))->all()])->all());
    $this->quoteLines = fn (): array => [
        ['Pokládka vinylu', '20.000', 'square_metre', 30000, 'price_list', $this->vinyl],
        ['Práce', '1.000', 'lump_sum', 1200000, 'said', null],
    ];
    $this->nothing = function (array $result, string $expected): void {
        expect($result)->toBe([$expected, true])->and(($this->drafts)())->toBe([])->and(($this->cards)())->toBe([]);
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('„vyfakturuj Novákovi tu nabídku“: koncept z položek přijaté verze s cenou z verze, ne z dnešního ceníku, a karta', function () {
    $quote = ($this->quote)($this->job);

    $result = ($this->call)(['quote_id' => $quote]);

    // Zákazník scény má zapsané číslo, takže faktura mu po souhlasu odejde SMS (#1921).
    expect($result)->toBe([ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of(1800000), sprintf(InvoiceCards::SENDS, 'SMS')).QuoteInvoice::SENTENCE, false])
        ->and(($this->cards)())->toBe([['pending', 1800000]])
        ->and(($this->drafts)())->toBe([[$this->job, ($this->quoteLines)()]]);
});

it('čekající koncept zakázky se použije a položky nabídky nahradí jeho položky', function () {
    $draft = DocumentDrafts::create($this->scene->company, job: $this->job);
    $quote = ($this->quote)($this->job);

    [, $error] = ($this->call)(['quote_id' => $quote, 'job_id' => $this->job]);

    expect($error)->toBeFalse()
        ->and(($this->drafts)())->toBe([[$this->job, ($this->quoteLines)()]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('state', Document::DRAFT)->pluck('id')->all()))->toBe([$draft]);
});

it('nabídka odeslaná, ale nepřijatá: nic se nezaloží a Bára dostane, že fakturu jde poslat s položkami', function () {
    $quote = ($this->quote)($this->job, accepted: false);

    ($this->nothing)(($this->call)(['quote_id' => $quote]), InvoiceJob::NOT_PROPOSED.'Nabídku zákazník nepřijal, položky z ní se do faktury nepřevezmou.'.QuoteInvoice::USE_LINES);
});

it('quote_id spolu s položkami, upravovanou fakturou nebo bez zakázky: nic se nezaloží', function (array $input) {
    $quote = ($this->quote)($this->job);
    // Upravovaná faktura je skutečný koncept zakázky, který Bára má z dřívějšího výsledku; nesmí se změnit.
    if (($input['invoice_id'] ?? null) === 'draft') {
        $input['invoice_id'] = DocumentDrafts::create($this->scene->company, job: $this->job);
        BlindFake::knows($input['invoice_id'], 'koncept z dřívějšího výsledku propose_invoice; test ten krok vynechává');
    }
    $before = ($this->drafts)();

    expect(($this->call)(['quote_id' => $quote, ...$input]))->toBe([QuoteInvoice::EXCLUSIVE, true])
        ->and(($this->drafts)())->toBe($before)->and(($this->cards)())->toBe([]);
})->with([
    'lines' => [['lines' => [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 100000, 'price_list_item_id' => null, 'vat_code' => null]]]],
    'invoice_id' => [['invoice_id' => 'draft', 'version' => 1]],
    'without_job' => [['without_job' => true]],
]);

it('quote_id se zakázkou jiného zákazníka: nic se nezaloží', function () {
    $quote = ($this->quote)($this->job);
    $other = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($other, 'jiná zakázka z přípravy testu');

    ($this->nothing)(($this->call)(['quote_id' => $quote, 'job_id' => $other]), QuoteInvoice::MISMATCH);
});

it('firma od nabídky změnila základ ceny: ceny se nepřevezmou ani nepřepočítají', function () {
    $quote = ($this->quote)($this->job);
    CompanyActions::run($this->scene->company, new RunStatement("update companies set price_basis = 'gross' where id = ?", [$this->scene->company->id]));

    ($this->nothing)(($this->call)(['quote_id' => $quote]), InvoiceJob::NOT_PROPOSED.'Firma od nabídky změnila, jestli ceny zadává s DPH, nebo bez; ceny z nabídky se proto nepřevezmou.'.QuoteInvoice::USE_LINES);
});

it('nabídka cizí firmy: nic nevidí, nic nezaloží', function () {
    $foreign = Companies::create('Cizí');
    $foreignJob = DocumentDrafts::job($foreign);
    $quote = CompanyActions::run($foreign, new CreateQuote($foreignJob, Quotes::content()))->data['quote_id'];
    Quotes::run($foreign, SendQuote::direct($quote, 1));
    Quotes::setState($foreign, $quote, Quote::ACCEPTED);
    BlindFake::knows($quote, 'nabídka cizí firmy: zkouška izolace');

    ($this->nothing)(($this->call)(['quote_id' => $quote]), QuoteInvoice::NOT_FOUND);
});
