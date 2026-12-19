<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Documents\Document;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\PriceList;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Zastaralé snímky v paměti nástrojů (#1717, varianta B; zakladatel 18. 12. 2026: „Hned po opravách A (Doporučeno)“). Živé
 * ověření 18./19. 12., scénář 5: Bára složila rozpad nabídky z výsledku `draft_quote` v paměti, zatímco řemeslník mezitím
 * položky na kartě přepsal. Snímek teď nese, čeho se týká a v jaké verzi (poslední událost agregátu v logu), a blok ho po
 * změně přehraje jako dřívější stav. Nabídka z `Quotes::content()`: 20 m² po 350 Kč (7 000 Kč), na kartě 380 Kč (7 600 Kč).
 * Model se nevolá, fake.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čtení nabídky a karta k odeslání, pak úprava položek na kartě; další zpráva | obě volání v paměti se značkou dřívějšího stavu, výsledek čtení celý pod ní |
 * | koncept z `draft_quote` (snímek zápisu, bez adresy záznamu) a karta, pak úprava položek na kartě | koncept v paměti se značkou dřívějšího stavu, celý pod ní |
 * | čtení nabídky, nic se nezměnilo; další zpráva | výsledek beze značky, doslova jako dřív |
 * | koncept faktury s kartou (`propose_invoice`), pak úprava položek na kartě | volání v paměti se značkou dřívějšího stavu |
 * | kontrola odpovědi v tahu po úpravě | podklady nemají zastaralý snímek mezi výsledky (opora „teď“ je jen tento tah) |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    PriceList::acceptSignatures();
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    InvoiceMessages::realOutbound();
    $this->scene = Appointments::scene();
    $this->company = $company = $this->scene->company;
    $this->quote = (string) CompanyActions::run($company, new CreateQuote(DocumentDrafts::job($company), Quotes::content()))->data['quote_id'];
    CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(30), $this->quote]));
    BlindFake::knows($this->quote, 'quote_id z výsledku draft_quote v dřívějším tahu');
    $this->read = Reply::withToolCall(GetRecordTool::NAME, ['address' => QuotesRecordKind::NAME.'/'.$this->quote], id: 'call_read');
    $this->send = Reply::withToolCall(SendQuoteTool::NAME, ['quote_id' => $this->quote], id: 'call_send');
    Turns::drainEvents();
});

/** Čekající karta firmy s příkazem `$command`. */
function staleSnapshotCard(mixed $test, string $command): Proposal
{
    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', $command)->where('status', ProposalStatus::Pending)->firstOrFail());
}

/** Řemeslník scény přepíše položky karty `$card` na `$lines` nad verzí `$version` dokladu; konzumenti logu doběhnou. */
function staleSnapshotEdit(mixed $test, Proposal $card, int $version, array $lines): void
{
    CompanyContext::run($test->company->id, fn () => app(CardLineEditors::class)->of($card)->revise(Actor::tradesman($test->company->id, $test->scene->workerId), $card, $version, $lines, (string) Str::uuid7()));
    app(EventConsumers::class)->run();
    Turns::drainEvents();
}

/** Přepíše cenu vinylu na kartě odeslání nabídky na 380 Kč. */
function staleSnapshotEditQuote(mixed $test): void
{
    staleSnapshotEdit($test, staleSnapshotCard($test, SendQuoteCommand::NAME), Quotes::load($test->company, $test->quote)->version,
        [['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 38000, 'vat_code' => null]]);
}

/** Text výsledku volání `$tool`, jak ho paměť nástrojů uložila. */
function staleSnapshotStored(mixed $test, string $tool): string
{
    return (string) collect(ToolMemories::records($test->company))->firstWhere('tool_name', $tool)?->result;
}

/** Výsledek volání `$tool` z paměti v systému tahu, s tím, co řemeslník napíše jako `$said`. */
function staleSnapshotRemembered(mixed $test, string $said, string $tool): string
{
    $remembered = null;
    ToolMemories::say($test->scene, $said, function (Prompt $prompt) use (&$remembered, $tool): Reply {
        $remembered = ToolMemories::remembered($prompt, $tool)['result'];

        return Reply::withText('Podívám se.');
    });

    return (string) $remembered;
}

it('úprava položek na kartě nabídky: čtení nabídky i karta k odeslání jsou v paměti dřívější stav', function () {
    ToolMemories::say($this->scene, 'Kolik dělá ta nabídka? Pošli ji Novákovi.', $this->read, $this->send);
    $read = staleSnapshotStored($this, GetRecordTool::NAME);
    $this->travel(2)->minutes();
    staleSnapshotEditQuote($this);
    $this->travel(2)->minutes();

    $model = ToolMemories::say($this->scene, 'Kolik ta nabídka teď dělá?', Reply::withText('Podívám se.'));
    $system = ToolMemories::system($model);
    $remembered = fn (string $tool): string => ToolMemories::remembered($model->prompts()[0], $tool)['result'];

    expect($read)->toContain($this->quote)
        ->and($remembered(GetRecordTool::NAME))->toBe(ToolMemoryBlock::STALE.$read)
        ->and($remembered(SendQuoteTool::NAME))->toStartWith(ToolMemoryBlock::STALE.ToolMemoryBlock::MARKER_INPUT_ONLY)
        ->and(substr_count($system, ToolMemoryBlock::STALE))->toBe(2);
});

it('koncept nabídky z draft_quote (výsledek zápisu bez adresy záznamu), pak úprava položek na kartě: koncept je v paměti dřívější stav', function () {
    $lines = [['name' => 'Pokládka vinylu', 'quantity' => '20', 'unit' => 'square_metre', 'unit_price' => 350, 'price_list_item_id' => null, 'vat_code' => null]];
    ToolMemories::say($this->scene, 'Vinyl 20 metrů po 350 a pošli to Novákovi.',
        Reply::withToolCall(DraftQuoteTool::NAME, ['quote_id' => $this->quote, 'job_id' => null, 'name' => null, 'person_id' => null, 'lines' => $lines, 'valid_days' => 30], id: 'call_draft'), $this->send);
    $drafted = staleSnapshotStored($this, DraftQuoteTool::NAME);
    $this->travel(2)->minutes();
    staleSnapshotEditQuote($this);
    $this->travel(2)->minutes();

    expect($drafted)->toContain($this->quote)
        ->and(staleSnapshotRemembered($this, 'Kolik to teď dělá?', DraftQuoteTool::NAME))->toBe(ToolMemoryBlock::STALE.$drafted);
});

it('nezměněná nabídka: čtení se v paměti přehraje beze značky, jako dřív', function () {
    ToolMemories::say($this->scene, 'Kolik dělá ta nabídka?', $this->read);
    $read = staleSnapshotStored($this, GetRecordTool::NAME);
    $this->travel(2)->minutes();

    $remembered = staleSnapshotRemembered($this, 'A kdy platí?', GetRecordTool::NAME);

    expect($remembered)->not->toContain(ToolMemoryBlock::STALE)
        ->and($remembered)->toBe($read)
        ->and($read)->toContain($this->quote);
});

it('úprava položek na kartě faktury: koncept faktury s kartou je v paměti dřívější stav', function () {
    DocumentDrafts::withDocumentDetails($this->company);
    CompanyActions::run($this->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$this->company->id]));
    Issuing::bankAccount($this->company);
    $job = DocumentDrafts::job($this->company);
    BlindFake::knows($job, 'zakázka z přípravy testu');
    $lines = [['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null]];
    ToolMemories::say($this->scene, 'Fakturuj Novákovi práci.', Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => $lines, 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null], id: 'call_invoice'));
    $draft = CompanyContext::run($this->company->id, fn () => DB::table('documents')->where('job_id', $job)->where('state', Document::DRAFT)->value('id'));
    $this->travel(2)->minutes();

    staleSnapshotEdit($this, staleSnapshotCard($this, IssueInvoiceCommand::NAME), DocumentDrafts::load($this->company, (string) $draft)->version,
        [['name' => 'Práce', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 15000, 'vat_code' => null]]);
    $this->travel(2)->minutes();

    expect(staleSnapshotRemembered($this, 'Kolik dělá ta faktura?', ProposeInvoiceTool::NAME))->toStartWith(ToolMemoryBlock::STALE);
});

it('kontrola odpovědi po úpravě na kartě nedostane zastaralé čtení mezi výsledky jako oporu', function () {
    ToolMemories::say($this->scene, 'Kolik dělá ta nabídka? Pošli ji Novákovi.', $this->read, $this->send);
    $this->travel(2)->minutes();
    staleSnapshotEditQuote($this);
    $this->travel(2)->minutes();
    TradesmanTurns::scriptedChecks();

    $model = ToolMemories::say($this->scene, 'Kolik ta nabídka teď dělá?', Reply::withText('Nabídka dělá 7 000 Kč.'), ReplyTurns::checkPasses());
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
    $message = ReplyTurns::firstMessage($checks[0]);
    $subject = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 32, JSON_THROW_ON_ERROR);

    expect(ToolMemories::system($model))->toContain(ToolMemoryBlock::STALE)
        ->and($subject['results'])->toBe([])
        ->and(json_encode($subject, JSON_UNESCAPED_UNICODE))->not->toContain(ToolMemoryBlock::HEADER);
});
