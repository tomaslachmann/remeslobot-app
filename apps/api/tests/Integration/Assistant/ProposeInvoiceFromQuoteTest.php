<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\InvoiceCard\InvoiceCards;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceDraftFacts;
use App\Domain\Assistant\Tools\ProposeInvoice\InvoiceJob;
use App\Domain\Assistant\Tools\ProposeInvoice\JobInvoiced;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\ProposeInvoice\QuoteInvoice;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Document;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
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
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\Issuing;
use Tests\Support\Documents\PdfDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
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
 * | plátce, dvě sazby (21 % a 12 %), desetinné množství, základ bez DPH i s DPH | částka karty haléřově = `payable` přijaté verze (review #2032 S1) |
 * | po vystavení faktury z nabídky totéž `quote_id` znovu | druhý koncept a karta; Bára dostane, co už je na zakázce vyfakturováno (ADR 0002) |
 * | jméno nebo `person_id` jiného zákazníka | nic se nezaloží; nesoulad |
 * | jméno, kterému odpovídá víc lidí | nic se nezaloží; Bára dostane kandidáty a radu, ne nesoulad (review #2032 L4) |
 * | zákazník sloučený do jiného člověka, staré `person_id` | vede na výsledného, koncept vznikne |
 * | firma od nabídky začala být plátcem | nic se nezaloží; Bára dostane důvod s číslem položky a že quote_id znovu nezkoušet (review #2032 L3) |
 * | přijatá nabídka se slevou 500 Kč (#2563), `quote_id` | koncept s položkou a řádkem „Sleva 500 Kč“, karta na 11 500 Kč = částka přijaté verze; Bára dostane, že faktura slevu nese |
 * | táž zakázka, `job_id` + nadiktované položky | koncept z nadiktovaných položek bez slevy (12 000 Kč); Bára dostane, že sleva z nabídky v něm není a čím ji převzít |
 * | táž zakázka, `quote_id` + položky / `job_id` bez položek | jako u nabídky bez slevy: nic se nezaloží a Bára dostane, co poslat |
 * | faktura z nabídky se slevou na položku; úprava, ve které ta položka chybí | věta s konceptem říká slevy slovy a že je model nemá posílat; po úpravě sleva na položku zmizí, Bára dostane která, sleva z celé nabídky zůstane |
 * | koncept z nadiktovaných položek, potom `quote_id` nabídky se slevou a stejnými položkami | koncept slevu dostane, i když se položky nemění |
 * | karta „Vystavit fakturu?“ založená dřív, než zákazník přijal nabídku se slevou; faktura bez zakázky přiřazená k takové zakázce | vystaví se, co řemeslník viděl; přiřadí se |
 * | nadiktované položky do konceptu z nabídky se slevou | sleva zůstane, Bára dostane, že je v částce odečtená |
 * | rozpracovaná faktura, dobropis k první vrátil polovinu slevy | koncept nese „Sleva 250 Kč“ a Bára to řekne |
 * | další faktura z téže nabídky, sleva v korunách | slevu nenese a Bára řekne, na které faktuře je; po stornu první ji nese |
 * | nabídka cizí firmy | nic nevidí, nic nezaloží |
 * | „vystav fakturu“, Bára čte zakázku | záznam zakázky v každém stavu nese přijaté nabídky s částkou; s adresou z něj vznikne koncept |
 * | totéž, když už na zakázce faktura je | záznam vedle nabídky nese, kolik je vyfakturováno a kolik faktur; bez faktury to pole nemá |
 * | odeslaná, ale nepřijatá nabídka, nebo čtenář bez uživatele (Hlídač) | záznam zakázky přijaté nabídky nenese |
 * | `job_id` bez položek (`lines` null i prázdné, i nad prázdným konceptem) a bez `quote_id` u zakázky s přijatými nabídkami | nic se nezaloží; Bára dostane jejich quote_id a co poslat |
 * | totéž, když už na zakázce faktura je | Bára k tomu dostane, kolik je už vyfakturováno |
 */

uses(CleanDatabase::class);

const DICTATED_LINE = ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null];

/** Nabídka na práci za 12 000 Kč se slevou 500 Kč z celé nabídky. */
function discountedQuoteContent(): QuoteContent
{
    return new QuoteContent([new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'non_payer', null, 'said')], 'net', '2026-11-05', null, discounts: [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
}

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
    $this->quote = fn (string $job, bool $accepted = true, ?QuoteContent $content = null): string => tap(CompanyActions::run($company, new CreateQuote($job, $content ?? new QuoteContent([
        new QuoteLine('Pokládka vinylu', '20.000', Unit::SquareMetre, 30000, 'non_payer', null, QuoteLine::FROM_PRICE_LIST, $this->vinyl),
        new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'non_payer', null, 'said'),
    ], 'net', '2026-11-05', null)))->data['quote_id'], function (string $quote) use ($company, $accepted) {
        expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        $accepted && Quotes::setState($company, $quote, Quote::ACCEPTED);
        BlindFake::knows($quote, 'nabídka z přípravy testu; Bára ji má ze složky hotové zakázky (finished_job) nebo ze záznamu zakázky (get_record)');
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

it('přijatá nabídka se slevou: faktura z quote_id nese řádek slevy a vyjde na haléř jako přijatá verze', function () {
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());

    $result = ($this->call)(['quote_id' => $quote]);

    $said = QuoteInvoice::SENTENCE.' Faktura nese i slevu z nabídky: 500 Kč. Řádky slevy dopočítá nástroj, mezi položky je neposílej.';
    expect($result)->toBe([ProposeDecision::PENDING.' '.sprintf(InvoiceCards::AMOUNT, SpokenAmount::of(1150000), sprintf(InvoiceCards::SENDS, 'SMS')).$said, false])
        ->and(($this->cards)())->toBe([['pending', Quotes::revision($this->scene->company, $quote)->totals['payable']]])
        ->and(($this->drafts)())->toBe([[$this->job, [['Práce', '1.000', 'lump_sum', 1200000, 'said', null], ['Sleva 500 Kč', '1.000', 'lump_sum', -50000, 'discount', null]]]]);
});

it('zakázka s přijatou nabídkou se slevou, nadiktované položky: faktura je, jak ji řemeslník řekl, a Bára dostane, že slevu nenese', function () {
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());

    [$text, $error] = ($this->call)(['job_id' => $this->job, 'lines' => [DICTATED_LINE]]);

    expect($error)->toBeFalse()
        ->and($text)->toEndWith(" Zákazník k téhle zakázce přijal nabídku se slevou (quote_id: {$quote}). Tahle faktura je z položek, jak je řekl řemeslník, a slevu z nabídky nenese; řekni mu to. Má-li být faktura podle nabídky i se slevou, pošli propose_invoice s jejím quote_id a s lines null.")
        ->and(($this->cards)())->toBe([['pending', 1200000]])
        ->and(($this->drafts)())->toBe([[$this->job, [['Práce', '1.000', 'lump_sum', 1200000, 'said', null]]]]);
});

it('zakázka s přijatou nabídkou bez slevy a nadiktované položky: věta o slevě se neříká', function () {
    ($this->quote)($this->job);

    [$text, $error] = ($this->call)(['job_id' => $this->job, 'lines' => [DICTATED_LINE]]);

    expect($error)->toBeFalse()->and($text)->not->toContain('slevu');
});

it('zakázka s přijatou nabídkou se slevou: quote_id s položkami a job_id bez položek nic nezaloží, jako u nabídky bez slevy', function () {
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());

    ($this->nothing)(($this->call)(['quote_id' => $quote, 'lines' => [DICTATED_LINE]]), QuoteInvoice::EXCLUSIVE);
    ($this->nothing)(($this->call)(['job_id' => $this->job]), sprintf(QuoteInvoice::ACCEPTED, $quote, ''));
});

it('koncept z nadiktovaných položek, potom quote_id nabídky se slevou a stejnými položkami: koncept slevu dostane', function () {
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());
    ($this->call)(['job_id' => $this->job, 'lines' => [DICTATED_LINE]]);

    [, $error] = ($this->call)(['quote_id' => $quote]);

    expect($error)->toBeFalse()
        ->and(array_column(($this->drafts)()[0][1], 3))->toBe([1200000, -50000])
        ->and(($this->cards)())->toBe([['withdrawn', 1200000], ['pending', 1150000]]);
});

it('faktura z nabídky se slevou na položku: koncept říká slevy slovy a úprava bez té položky slevu zahodí a Bára dostane kterou', function () {
    $content = new QuoteContent([
        new QuoteLine('Práce', '1.000', Unit::LumpSum, 1200000, 'non_payer', null, 'said', key: 1),
        new QuoteLine('Materiál', '1.000', Unit::LumpSum, 300000, 'non_payer', null, 'said', key: 2),
    ], 'net', '2026-11-05', null, discounts: [new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $quote = ($this->quote)($this->job, content: $content);
    ($this->call)(['quote_id' => $quote]);
    $company = $this->scene->company;
    [$facts, $data] = CompanyContext::run($company->id, fn () => [InvoiceDraftFacts::of(Document::query()->firstOrFail()), InvoiceDraftFacts::data(Document::query()->firstOrFail())]);
    $before = ($this->cards)();

    [$text, $error] = ($this->call)(['job_id' => $this->job, 'lines' => [[...DICTATED_LINE, 'name' => 'Materiál', 'unit_price' => 3000]]]);

    expect($data['discounts'])->toBe(['10 % na položku „Práce“', '500 Kč'])
        ->and(array_column($data['lines'], 'name'))->toBe(['Práce', 'Materiál'])
        ->and($facts)->toEndWith(' Slevu (discounts) mezi položky neposílej: faktura si ji drží sama a po úpravě položek ji nástroj dopočítá znovu.')
        // 12 000 − 1 200 + 3 000 − 500.
        ->and($before)->toBe([['pending', 1330000]])
        ->and($error)->toBeFalse()
        ->and($text)->toContain(' Sleva na položku, která ve faktuře už není, zmizela s ní: 10 % na položku „Práce“. Řekni to řemeslníkovi.')
        ->and(($this->cards)())->toBe([['withdrawn', 1330000], ['pending', 250000]])
        ->and(($this->drafts)())->toBe([[$this->job, [['Materiál', '1.000', 'lump_sum', 300000, 'said', null], ['Sleva 500 Kč', '1.000', 'lump_sum', -50000, 'discount', null]]]]);
});

it('nadiktované položky do konceptu, který slevu z nabídky nese: sleva zůstane a Bára dostane, ať ji řemeslníkovi řekne', function () {
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());
    ($this->call)(['quote_id' => $quote]);

    [$text, $error] = ($this->call)(['job_id' => $this->job, 'lines' => [[...DICTATED_LINE, 'name' => 'Záloha', 'unit_price' => 5000]]]);
    [$terms] = ($this->call)(['job_id' => $this->job, 'due_days' => 7]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(' Faktura i s těmihle položkami dál nese slevu z přijaté nabídky: 500 Kč. Řekni řemeslníkovi, že je v částce odečtená.')
        ->and($text)->not->toContain('slevu z nabídky nenese')
        // Změna jen splatnosti položky ani slevu nemění.
        ->and($terms)->not->toContain('dál nese slevu')
        ->and(array_column(($this->cards)(), 1))->toBe([1150000, 450000, 450000]);
});

it('druhá faktura z téže nabídky: sleva v korunách je už na první, Bára to řekne schválenou větou; po stornu první ji faktura zase nese', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());
    ($this->call)(['quote_id' => $quote]);
    $draft = fn (): string => CompanyContext::run($company->id, fn () => (string) Document::query()->where('state', Document::DRAFT)->value('id'));
    $first = DiscountedInvoices::issue($company, $draft());
    $given = ' Sleva 500 Kč už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám. Řekni to řemeslníkovi.';

    [$second, $error] = ($this->call)(['quote_id' => $quote]);
    $version = DocumentDrafts::load($company, $draft())->version;
    [$again] = ($this->call)(['quote_id' => $quote]);
    $unchanged = DocumentDrafts::load($company, $draft())->version;
    [$edited] = ($this->call)(['job_id' => $this->job, 'lines' => [[...DICTATED_LINE, 'unit_price' => 4000]]]);
    PdfDocuments::creditNote($company, $first);
    [$released] = ($this->call)(['quote_id' => $quote]);

    expect($error)->toBeFalse()
        ->and($second)->toContain(QuoteInvoice::SENTENCE.$given)
        ->and($second)->not->toContain('nese i slevu')
        // Totéž volání podruhé koncept nepřepisuje a řekne totéž.
        ->and($unchanged)->toBe($version)
        ->and($again)->toContain($given)
        // Úprava druhé faktury o slevě nemluví: koncept ji nenese a z nabídky už je.
        ->and($edited)->not->toContain('slevu')
        ->and($released)->toContain('Faktura nese i slevu z nabídky: 500 Kč.')
        ->and($released)->not->toContain('znovu nedávám')
        ->and(array_column(array_slice(($this->cards)(), -1), 1))->toBe([1150000]);
});

it('rozpracovaná faktura, jejíž slevu mezitím dostala jiná: další volání ji bez slevy přepočte a řekne to, i bez položek', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());
    ($this->call)(['quote_id' => $quote]);
    // Souběžně založená druhá faktura z téže nabídky se vystaví dřív.
    DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));

    [$text, $error] = ($this->call)(['job_id' => $this->job]);

    expect($error)->toBeFalse()
        ->and($text)->toContain(' Sleva 500 Kč už je na faktuře '.DiscountedInvoices::number($company, 1).', na tuhle ji znovu nedávám. Řekni to řemeslníkovi.')
        ->and(array_column(($this->drafts)()[0][1], 0))->toBe(['Práce'])
        ->and(($this->cards)())->toBe([['withdrawn', 1150000], ['pending', 1200000]]);
});

it('rozpracovaná faktura, které dobropis k první faktuře uvolnila polovinu slevy: další volání ji zapíše a Bára řekne skutečný zbytek', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job, content: discountedQuoteContent());
    ($this->call)(['quote_id' => $quote]);
    $first = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, $quote));
    ($this->call)(['job_id' => $this->job]);
    // Z 12 000 − 500 se vrátí polovina, tedy i 250 Kč ze slevy.
    PdfDocuments::creditNote($company, $first, [CreditNotes::quantity(1, '0.5')], -575000);

    [$text, $error] = ($this->call)(['job_id' => $this->job]);
    $rows = array_column(($this->drafts)()[0][1], 0);
    [$again] = ($this->call)(['job_id' => $this->job]);

    expect($error)->toBeFalse()
        ->and($text)->toContain('dál nese slevu z přijaté nabídky: 250 Kč. Řekni řemeslníkovi, že je v částce odečtená.')
        ->and(CompanyContext::run($company->id, fn () => InvoiceDraftFacts::data(Document::query()->where('state', Document::DRAFT)->sole()))['discounts'] ?? null)->toBe(['250 Kč'])
        ->and($text)->not->toContain('znovu nedávám')
        ->and($rows)->toBe(['Práce', 'Sleva 250 Kč'])
        ->and(array_column(array_slice(($this->cards)(), -1), 1))->toBe([1175000])
        // Podruhé se nic nezměnilo, takže o slevě nemluví.
        ->and($again)->not->toContain('dál nese slevu');
});

it('koncept faktury bez slevy: věta s konceptem o slevě nemluví', function () {
    $quote = ($this->quote)($this->job);
    ($this->call)(['quote_id' => $quote]);

    [$facts, $data] = CompanyContext::run($this->scene->company->id, fn () => [InvoiceDraftFacts::of(Document::query()->firstOrFail()), InvoiceDraftFacts::data(Document::query()->firstOrFail())]);

    expect(array_key_exists('discounts', $data))->toBeFalse()->and($facts)->not->toContain('discounts');
});

it('karta „Vystavit fakturu?“ založená dřív, než zákazník přijal nabídku se slevou: schválení vystaví, co řemeslník viděl', function () {
    $quote = ($this->quote)($this->job, accepted: false, content: discountedQuoteContent());
    [, $error] = ($this->call)(['job_id' => $this->job, 'lines' => [DICTATED_LINE]]);
    $company = $this->scene->company;
    $card = CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueInvoiceCommand::NAME])->where('status', 'pending')->first());
    Quotes::setState($company, $quote, Quote::ACCEPTED);

    $answer = Proposals::answer($company, $this->scene->workerId, (string) $card->id, ['decision' => 'approve'], new DeviceSignature($card->payload_hash, Issuing::SIGNED));
    app(EventConsumers::class)->run();
    Turns::drainEvents();

    expect([$error, $answer->ok()])->toBe([false, true])
        ->and(CompanyContext::run($company->id, fn () => Document::query()->get()->map(fn (Document $document) => [$document->state, $document->totals['payable'] ?? null])->all()))->toBe([[Document::ISSUED, 1200000]])
        ->and(CompanyContext::run($company->id, fn () => app(FailedSteps::class)->reasons([(string) $card->id])))->toBe([]);
});

it('fakturu bez zakázky jde přiřadit k zakázce s přijatou nabídkou se slevou', function () {
    ($this->quote)($this->job, content: discountedQuoteContent());
    $company = $this->scene->company;
    $person = CompanyContext::run($company->id, fn () => (string) DB::table('jobs')->where('id', $this->job)->value('customer_person_id'));
    BlindFake::knows($person, 'zákazník z přípravy testu');
    [, $error] = ($this->call)(['person_id' => $person, 'without_job' => true, 'lines' => [DICTATED_LINE]]);
    $draft = CompanyContext::run($company->id, fn () => (string) Document::query()->whereNull('job_id')->value('id'));

    $result = CompanyActions::run($company, new AssignDocumentToJob($draft, $this->job));

    expect([$error, $result->ok()])->toBe([false, true])
        ->and(CompanyContext::run($company->id, fn () => Document::query()->find($draft)?->job_id))->toBe($this->job);
});

it('zakázka se dvěma přijatými nabídkami: faktura z té bez slevy slevu nenese, z té se slevou ano', function () {
    $plain = ($this->quote)($this->job);
    $discounted = ($this->quote)($this->job, content: discountedQuoteContent());

    [$first] = ($this->call)(['quote_id' => $plain]);
    $payable = ($this->cards)();
    [$second, $error] = ($this->call)(['quote_id' => $discounted]);

    expect($error)->toBeFalse()->and($first)->toEndWith(QuoteInvoice::SENTENCE)->and($second)->toContain('Faktura nese i slevu z nabídky: 500 Kč.')
        ->and($payable)->toBe([['pending', 1800000]])
        ->and(($this->cards)())->toBe([['withdrawn', 1800000], ['pending', 1150000]]);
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
    'lines' => [['lines' => [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 1000, 'price_list_item_id' => null, 'vat_code' => null]]]],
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

it('plátce, dvě sazby a desetinné množství: částka karty je haléřově částka přijaté verze', function (string $basis) {
    $company = $this->scene->company;
    PriceList::vatPayer($company, true);
    CompanyActions::run($company, new RunStatement('update companies set price_basis = ? where id = ?', [$basis, $company->id]));
    $quote = ($this->quote)($this->job, content: new QuoteContent([
        new QuoteLine('Lepidlo', '2.375', Unit::Kilogram, 12345, 'standard', 'reduced', 'said'),
        new QuoteLine('Práce', '7.250', Unit::Hour, 45679, 'standard', 'standard', 'said'),
        new QuoteLine('Spárovačka', '0.333', Unit::Kilogram, 9999, 'standard', 'reduced', 'said'),
    ], $basis, '2026-11-05', null));
    $payable = Quotes::revision($company, $quote)->totals['payable'];

    [, $error] = ($this->call)(['quote_id' => $quote]);

    expect($error)->toBeFalse()->and(($this->cards)())->toBe([['pending', $payable]]);
})->with(['bez DPH' => ['net'], 's DPH' => ['gross']]);

it('po vystavení faktury z nabídky totéž quote_id znovu: druhý koncept a Bára dostane, co už je vyfakturováno', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job);
    ($this->call)(['quote_id' => $quote]);
    $first = CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->value('id'));
    expect(Issuing::run($company, Issuing::action($company, $first))->ok())->toBeTrue();

    [$text, $error] = ($this->call)(['quote_id' => $quote]);

    expect($error)->toBeFalse()
        ->and($text)->toStartWith(ProposeDecision::PENDING)
        ->and($text)->toContain(sprintf(JobInvoiced::SAID, 'Koupelna Nováková', SpokenAmount::of(1800000), 1))
        ->and($text)->toContain(QuoteInvoice::SENTENCE)
        ->and(($this->drafts)())->toBe([[$this->job, ($this->quoteLines)()]]);
});

it('jméno nebo person_id jiného zákazníka: nic se nezaloží', function (string $field) {
    $quote = ($this->quote)($this->job);
    $eva = People::create($this->scene->company, 'Eva Malá', '777555111');
    BlindFake::knows($eva, 'jiný zákazník z přípravy testu');

    ($this->nothing)(($this->call)(['quote_id' => $quote, $field => $field === 'name' ? 'Eva Malá' : $eva]), QuoteInvoice::MISMATCH);
})->with(['name', 'person_id']);

it('jméno, kterému odpovídá víc lidí: Bára dostane kandidáty a radu, ne nesoulad', function () {
    $quote = ($this->quote)($this->job);
    People::create($this->scene->company, 'Jan Novák', '777555222');

    [$text] = ($this->call)(['quote_id' => $quote, 'name' => 'Jan Novák']);

    expect($text)->toContain(InvoiceJob::AFTER_CANDIDATES)->not->toContain(QuoteInvoice::MISMATCH)
        ->and(($this->drafts)())->toBe([])->and(($this->cards)())->toBe([]);
});

it('zákazník sloučený do jiného člověka: staré person_id vede na výsledného a koncept vznikne', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job);
    $old = Jobs::load($company, $this->job)->customer_person_id;
    $into = People::create($company, 'Jan Novák ml.', '777555333');
    People::merge($company, $old, $into);
    BlindFake::knows($old, 'zákazník z dřívějšího výsledku, mezitím sloučený');

    [, $error] = ($this->call)(['quote_id' => $quote, 'person_id' => $old]);

    expect($error)->toBeFalse()->and(($this->drafts)())->toBe([[$this->job, ($this->quoteLines)()]]);
});

it('firma od nabídky začala být plátcem: nic se nezaloží a Bára dostane důvod a radu bez opakování', function () {
    $quote = ($this->quote)($this->job);
    PriceList::vatPayer($this->scene->company, true);

    [$text, $error] = ($this->call)(['quote_id' => $quote]);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(InvoiceJob::NOT_PROPOSED.'položka 1: ')
        ->and($text)->toEndWith(QuoteInvoice::NOT_TRANSFERABLE)
        ->and(($this->drafts)())->toBe([])->and(($this->cards)())->toBe([]);
});

it('záznam zakázky v každém stavu nese přijatou nabídku s částkou a faktura s adresou z něj vznikne', function (string $status) {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job);
    CompanyActions::run($company, new RunStatement('update jobs set status = ? where id = ?', [$status, $this->job]));

    $record = CompanyContext::run($company->id, fn () => app(RecordKinds::class)->readForModel("jobs/{$this->job}", $this->scene->tradesman()));

    expect($record['accepted_quotes'] ?? null)->toBe([['address' => "quotes/{$quote}", 'revision_no' => 1, 'payable' => '18 000 Kč']])
        ->and($record)->not->toHaveKey('already_invoiced');

    [, $error] = ($this->call)(['quote_id' => $record['accepted_quotes'][0]['address']]);

    expect($error)->toBeFalse()->and(($this->drafts)())->toBe([[$this->job, ($this->quoteLines)()]]);
})->with(['completed', 'agreed']);

it('záznam zakázky nepřijatou nabídku nenese a čtenáři bez uživatele nedá ani přijatou', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job, accepted: false);
    $read = fn (Actor $actor): array => CompanyContext::run($company->id, fn () => app(RecordKinds::class)->readForModel("jobs/{$this->job}", $actor)) ?? [];

    expect($read($this->scene->tradesman()))->not->toHaveKey('accepted_quotes');

    Quotes::setState($company, $quote, Quote::ACCEPTED);

    expect($read($this->scene->tradesman()))->toHaveKey('accepted_quotes')
        ->and($read(Actor::assistant($company->id)))->not->toHaveKey('accepted_quotes');
});

it('zakázka bez položek i quote_id: nic se nezaloží a Bára dostane quote_id přijatých nabídek, ne jen žádost o položky', function (?array $lines) {
    $first = ($this->quote)($this->job);
    $second = ($this->quote)($this->job);
    ($this->quote)($this->job, accepted: false);

    ($this->nothing)(($this->call)(['job_id' => $this->job, 'lines' => $lines]), sprintf(QuoteInvoice::ACCEPTED, "{$first}, {$second}", ''));
})->with(['lines null' => [null], 'lines prázdné' => [[]]]);

it('prázdný koncept zakázky bez položek z volání: Bára dostane tutéž radu o přijaté nabídce', function () {
    $draft = DocumentDrafts::create($this->scene->company, job: $this->job);
    $quote = ($this->quote)($this->job);

    expect(($this->call)(['job_id' => $this->job]))->toBe([sprintf(QuoteInvoice::ACCEPTED, $quote, ''), true])
        ->and(($this->cards)())->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Document::query()->where('state', Document::DRAFT)->pluck('id')->all()))->toBe([$draft]);
});

it('přijatá nabídka už vyfakturovaná: záznam zakázky i rada na volání bez položek řeknou i to, kolik je na zakázce vyfakturováno', function () {
    $company = $this->scene->company;
    $quote = ($this->quote)($this->job);
    ($this->call)(['quote_id' => $quote]);
    $first = CompanyContext::run($company->id, fn () => Document::query()->where('state', Document::DRAFT)->value('id'));
    expect(Issuing::run($company, Issuing::action($company, $first))->ok())->toBeTrue();

    // Čtení zakázky řekne totéž, co rada nástroje.
    $record = CompanyContext::run($company->id, fn () => app(RecordKinds::class)->readForModel("jobs/{$this->job}", $this->scene->tradesman()));
    [$text, $error] = ($this->call)(['job_id' => $this->job]);

    expect($record['already_invoiced'] ?? null)->toBe(['after_credit_notes' => '18 000 Kč', 'issued_invoices' => 1])
        ->and($error)->toBeTrue()
        ->and($text)->toBe(sprintf(QuoteInvoice::ACCEPTED, $quote, ' Na zakázce „Koupelna Nováková“ je už vyfakturováno 18 000 Kč po dobropisech, vystavených faktur: 1.'))
        ->and(($this->drafts)())->toBe([]);
});
