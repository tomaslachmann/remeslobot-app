<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\InvoiceCard\IssueByAgreement;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Document;
use App\Domain\Files\Files;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Rules;
use Tests\Support\Signatures\DeviceKey;

/*
 * „Novákovi faktury vystavuj sama“ (#1617): fakturu z pokynu řemeslníka vystaví a pošle Bára sama, když na to má dohodu,
 * kterou řemeslník podepsal; dohoda nahradí podpis karty (zakladatel 5. 11. 2026, #275) a karta se nečeká (8. 12. 2026:
 * „Kartu schválí dohoda (Doporučeno)“). Přes šev tahu řemeslníka s fake modelem a se skutečným podpisem.
 *
 * | situace | výsledek |
 * |---|---|
 * | „Novákovi faktury vystavuj sama“ | karta s podpisem řekne, co se povolí; po podpisu další faktura odejde bez podpisu |
 * | dohoda pro Nováka nebo pro firmu, „vystav Novákovi fakturu“ | faktura vystavená a poslaná, vystavil ji parťák, žádost o podpis nevznikne, výsledek dostane tentýž tah |
 * | bez dohody; dohoda jen pro jiného zákazníka; firma sama, ale u Nováka „zeptej se“; Novák „mluvím jen já“ | karta čeká na podpis jako dnes, nic se nevystaví |
 * | dohoda bez podpisu (zapsaná mimo akci) | karta čeká na podpis |
 * | dohoda odvolaná mezi souhlasem a vystavením | nic se nevystaví, výsledek „nešlo to“ |
 * | karta čekala už před dohodou, Bára ji založí znovu | tutéž kartu vyřídí dohoda |
 * | „jen připrav“; Bára `intent` nepošle; pokyn v jeho zprávě není | karta čeká na podpis a telefon ho nabídne |
 * | upozornění na kartě (zakladatel 23. 12. 2026: „Vystaví sama a upozornění řekne (Doporučeno)“) | faktura vystavená a poslaná, výsledek nese upozornění; bez dohody karta čeká a po jeho potvrzení ho výsledek neopakuje |
 * | nerozhodnutá účtenka, nákupní cena s nejasnou DPH | karta čeká, výsledek řekne proč |
 * | „nikdy mu sama nepiš“ (zakladatel 22. 12. 2026: „Počkat na mě (Doporučeno)“) | karta čeká, výsledek řekne proč; po Face ID se faktura vystaví a pošle |
 * | „na zprávy se mě nejdřív zeptej“ u Nováka i pro firmu (zakladatel 22. 12. 2026: „Poslat hned (Doporučeno)“) | faktura vystavená a poslaná hned |
 * | koncept se napřed připraví a doplní v témže tahu | odejde jedna faktura se vším |
 * | z konceptu zmizela položka, změnila se cena, množství, jednotka nebo sazba | karta čeká i na zopakované volání; po další zprávě řemeslníka odejde |
 * | podle dohody vystavená faktura s přidanou položkou | výsledek se na změny položek už neptá |
 * | dohoda ve čtvrtek ve 20:00 | faktura vystavená hned, zpráva čeká do pátku 8:00 a výsledek to říká (#2549) |
 * | řemeslník zahajování zpráv vypnul | karta čeká, výsledek řekne proč; po Face ID se faktura vystaví a pošle (#2549) |
 * | dvě faktury z jedněch slov | druhá čeká |
 * | tah obnovený po rozhodnutí dohodou | druhá faktura ani koncept nevznikne |
 * | zákaz psát domluvený mezi souhlasem a odesláním | faktura je vystavená, zpráva neodejde a výsledek řekne proč |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-26 10:00');
    $this->scene = Appointments::scene();
    $company = $this->company = $this->scene->company;
    DocumentDrafts::withDocumentDetails($company);
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    Issuing::bankAccount($company);
    $this->job = DocumentDrafts::job($company);
    $this->novak = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($this->job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    // Dohoda o vystavení faktur; vrátí ID verze. Další tah je o minutu později, ať ji jde i nahradit.
    $this->agree = function (string $scope, ?string $id, string $level = AutonomyKind::ACT, ?string $supersedes = null) use ($company): string {
        $version = Rules::id(Rules::agree($company, AutonomyKind::NAME, $scope, $id, Rules::COMPOSED, ['level' => $level, 'area' => 'money'], supersedes: $supersedes));
        $this->travel(1)->minutes();

        return $version;
    };
    $this->card = fn (): Proposal => CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', IssueInvoiceCommand::NAME)->sole());
    // Řemeslník kartu potvrdí v telefonu Face ID nebo kódem.
    $this->confirm = function (Proposal $card) use ($company): void {
        $answer = SendAt::tapped($company, $card->id, ['decision' => 'approve']);
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($company->id, $card->id, $card->payload_hash, $answer));
        Proposals::answer($company, $this->scene->workerId, $card->id, $answer, new DeviceSignature($card->payload_hash, $signature));
        Turns::drainEvents();
    };
    $this->invoices = fn (): array => CompanyContext::run($company->id, fn () => Document::query()->orderBy('created_at')->pluck('state')->all());
    Turns::drainEvents();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

const INVOICE_BY_AGREEMENT_SAID = 'Vystav Novákovi fakturu za práci 12 000.';

/**
 * Volání faktury pro Nováka s pokynem ji vystavit; `$input` přepíše jeho vstup.
 *
 * @param  array<string, mixed>  $input
 */
function invoiceByAgreementCall(mixed $test, array $input = [], string $id = 'call_invoice'): Reply
{
    return Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $test->job, 'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false,
        'lines' => [invoiceByAgreementLine('Práce', 12000)], 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null,
        'intent' => IssueByAgreement::ISSUE, 'said' => 'Vystav Novákovi fakturu', ...$input], id: $id);
}

/** @return array<string, mixed> */
function invoiceByAgreementLine(string $name, float $price, array $more = []): array
{
    return ['name' => $name, 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => $price, 'price_list_item_id' => null, 'vat_code' => null, ...$more];
}

/** Zpráva řemeslníka a tah s voláními `$calls` (jinak jedno {@see invoiceByAgreementCall()}); vrátí model tahu. */
function invoiceByAgreementTurn(mixed $test, string $text = INVOICE_BY_AGREEMENT_SAID, Reply ...$calls): FakeModel
{
    $model = TradesmanTurns::ask($test->scene, $text, [...($calls === [] ? [invoiceByAgreementCall($test)] : array_values($calls)), Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    // Další zpráva řemeslníka je pozdější než všechno z tohohle tahu.
    $test->travel(1)->minutes();

    return $model;
}

/** Účtenka zakázky s jednou položkou „Lepidlo“ za 389,90 Kč; vrátí ID nákladu. */
function invoiceByAgreementReceipt(mixed $test): string
{
    FileFixtures::bindRetention();
    $photo = app(Files::class)->storeTrusted(Actor::system($test->company->id), FileFixtures::stream(FileFixtures::png('hornbach')), 'company', $test->company->id, 'communication');
    $cost = CompanyActions::string(CompanyActions::run($test->company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, $test->job, 'Hornbach', '2026-11-20', 38990, 'CZK', null, []), actor: $test->scene->tradesman())->data['cost_id'] ?? null, 'Účtenka se nezapsala.');
    CompanyActions::run($test->company, new RecordReceiptLines($cost, $photo, [['position' => 1, 'name' => 'Lepidlo', 'quantity' => '1', 'unit' => 'package', 'unit_price' => 38990, 'total' => 38990, 'unclear' => []]]), actor: $test->scene->tradesman());

    return $cost;
}

/** Firma bez zápisu v rejstříku: karta faktury nese upozornění `registry_entry_missing`. */
function invoiceByAgreementWithoutRegistryEntry(mixed $test): void
{
    CompanyActions::run($test->company, new RunStatement('update companies set registry_entry = null where id = ?', [$test->company->id]));
}

/** Text výsledku nástroje faktury. */
function invoiceByAgreementResult(FakeModel $model, int $call = 0): string
{
    return ReplyTurns::results($model)[$call][0];
}

it('podepsaná dohoda: fakturu Bára vystaví a pošle sama, bez podpisu a bez žádosti o něj', function (string $scope) {
    ($this->agree)($scope, $scope === 'person' ? $this->novak : null);

    $model = invoiceByAgreementTurn($this);
    $card = ($this->card)();
    $issued = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', IssueDocument::class)->sole());
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1)
        ->and([$card->status, $card->outcome, $card->requires_signature, $card->signature, $card->signature_request])->toBe([ProposalStatus::Answered, SettlementOutcome::Approved, true, null, null])
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true])
        ->and([$issued->actor_kind, $issued->outcome])->toBe(['assistant', 'ok'])
        // Výsledek s číslem a částkou dostane tentýž tah.
        ->and(json_encode(end($turn)->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain('je vystavená na 12 000 Kč');
})->with(['pro Nováka' => 'person', 'pro celou firmu' => 'company']);

it('bez dohody, která na zákazníka platí, karta čeká na podpis jako dnes', function (Closure $before) {
    $before($this);

    $model = invoiceByAgreementTurn($this);
    $card = ($this->card)();

    expect(invoiceByAgreementResult($model))->not->toContain('podle vaší dohody')
        ->and(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and([$card->status, $card->requires_signature, $card->signature_request === null])->toBe([ProposalStatus::Pending, true, false]);
})->with([
    'žádná dohoda' => [fn () => null],
    'jen pro jiného zákazníka' => [fn (mixed $test) => ($test->agree)('person', $test->scene->customerId)],
    'firma sama, u Nováka „zeptej se“' => [function (mixed $test): void {
        ($test->agree)('company', null);
        ($test->agree)('person', $test->novak, AutonomyKind::ASK);
    }],
    'Novák „mluvím jen já“' => [function (mixed $test): void {
        ($test->agree)('person', $test->novak);
        Outbound::silent($test->company, $test->novak);
    }],
    'dohoda bez podpisu' => [function (mixed $test): void {
        // Akce dohod ji nezapíše, proto surový řádek.
        $row = Rules::row($test->company, Rules::identity($test->company), AutonomyKind::NAME, 'Faktury vystavuj sama.', '['.now()->toIso8601String().',)', 'person', $test->novak);
        Rules::run($test->company, new InsertRow('rule_versions', [...$row, 'params' => '{"level": "act", "area": "money"}']));
    }],
]);

it('co má napřed vidět řemeslník, dohoda nevystaví: karta čeká a telefon mu nabídne Face ID nebo kód', function (?string $why, array $input, ?Closure $before = null) {
    ($this->agree)('person', $this->novak);
    $extra = $before === null ? [] : $before($this);

    $model = invoiceByAgreementTurn($this, INVOICE_BY_AGREEMENT_SAID, invoiceByAgreementCall($this, [...$input, ...$extra]));
    $card = ($this->card)();
    $result = invoiceByAgreementResult($model);

    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->signatureRequest())->not->toBeNull()
        ->and($result)->not->toContain('schválila sama');
    $why === null
        ? expect($result)->not->toContain('faktury vystavuješ sama')
        : expect($result)->toContain(sprintf(IssueByAgreement::HELD, $why));
})->with([
    '„jen připrav“' => [null, ['intent' => IssueByAgreement::PREPARE, 'said' => null]],
    'pokyn ve zprávě není' => [IssueByAgreement::NOT_HIS_WORDS, ['said' => 'Pošli to zákazníkovi']],
    'pokyn chybí' => [IssueByAgreement::NOT_HIS_WORDS, ['said' => null]],
    'nerozhodnutá účtenka' => [IssueByAgreement::RECEIPTS_UNDECIDED, [], function (mixed $test): array {
        invoiceByAgreementReceipt($test);

        return [];
    }],
    'nákupní cena, u které není jasné DPH' => [IssueByAgreement::PRICE_UNCLEAR, [], function (mixed $test): array {
        PriceList::vatPayer($test->company, true);
        $cost = invoiceByAgreementReceipt($test);
        BlindFake::knows($cost, 'náklad z přípravy testu; Bára ho má z hledání nákladů, test ten krok vynechává');

        return ['lines' => [invoiceByAgreementLine('Lepidlo', 389.9, ['unit' => 'package', 'vat_code' => 'standard', 'cost_id' => $cost, 'receipt_item' => 1])]];
    }],
    '„nikdy mu sama nepiš“' => [IssueByAgreement::NEVER_WRITES, [], function (mixed $test): array {
        Rules::agree($test->company, NeverInitiateKind::NAME, 'person', $test->novak, Rules::COMPOSED, ['forbids' => true]);

        return [];
    }],
]);

it('upozornění na kartě dohodu nedrží: faktura se vystaví a pošle a věta o výsledku v tomtéž tahu upozornění řekne', function () {
    invoiceByAgreementWithoutRegistryEntry($this);
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this);
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1)
        ->and(($this->card)()->signature_request)->toBeNull()
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('je vystavená na 12 000 Kč')->toEndWith(IssueInvoiceCommand::NO_REGISTRY_ENTRY)
        // Dostane ji tentýž tah, ne až další.
        ->and(json_encode(end($turn)->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain(IssueInvoiceCommand::NO_REGISTRY_ENTRY);
});

it('údaj o zápisu doplněný mezi kartou a vystavením: rozhoduje vystavená faktura, ne snímek karty', function () {
    invoiceByAgreementWithoutRegistryEntry($this);
    ($this->agree)('person', $this->novak);
    CardOutcomeWaits::worker(fn () => CompanyActions::run($this->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$this->company->id])));

    invoiceByAgreementTurn($this);

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(data_get(($this->card)()->payload, 'command.input.preview.warnings.0.code'))->toBe('registry_entry_missing')
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('je vystavená na 12 000 Kč')->not->toContain(IssueInvoiceCommand::NO_REGISTRY_ENTRY);
});

it('upozornění na kartě bez platné dohody: karta čeká jako dřív a po jeho potvrzení ho výsledek neopakuje', function (?string $level) {
    invoiceByAgreementWithoutRegistryEntry($this);
    $level === null ? null : ($this->agree)('person', $this->novak, $level);

    invoiceByAgreementTurn($this);
    $card = ($this->card)();
    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and([$card->status, $card->signature_request === null])->toBe([ProposalStatus::Pending, false]);
    ($this->confirm)($card);

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toContain('je vystavená na 12 000 Kč')->not->toContain(IssueInvoiceCommand::NO_REGISTRY_ENTRY);
})->with(['žádná dohoda' => [null], 'dohoda „zeptej se“' => [AutonomyKind::ASK]]);

it('„nikdy mu sama nepiš“: faktura počká na řemeslníka a po Face ID se vystaví a pošle', function (array $ban) {
    ($this->agree)('person', $this->novak);
    Rules::agree($this->company, NeverInitiateKind::NAME, 'person', $this->novak, Rules::COMPOSED, ['forbids' => true, ...$ban]);

    invoiceByAgreementTurn($this);
    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([]);
    ($this->confirm)(($this->card)());

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
})->with(['o ničem' => [[]], 'jen o penězích' => [['topic' => 'money']]]);

it('„na zprávy se mě nejdřív zeptej“ fakturu nedrží: dohoda o fakturách ji hned vystaví a pošle', function (string $scope) {
    ($this->agree)('person', $this->novak);
    Rules::id(Rules::agree($this->company, AutonomyKind::NAME, $scope, $scope === 'person' ? $this->novak : null, Rules::COMPOSED, ['level' => AutonomyKind::ASK, 'area' => 'messages']));

    $model = invoiceByAgreementTurn($this);

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
})->with(['u Nováka' => 'person', 'pro celou firmu' => 'company']);

it('bez údaje intent se faktura jen připraví', function () {
    ($this->agree)('person', $this->novak);
    $call = invoiceByAgreementCall($this)->toolCalls()[0]->input;
    unset($call['intent'], $call['said']);

    invoiceByAgreementTurn($this, INVOICE_BY_AGREEMENT_SAID, Reply::withToolCall(ProposeInvoiceTool::NAME, $call, id: 'call_invoice'));

    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(($this->card)()->signatureRequest())->not->toBeNull();
});

it('koncept připravený a doplněný v témže tahu odejde jako jedna faktura se vším', function () {
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this, 'Vystav Novákovi fakturu za práci 12 000 a přidej dopravu 500.',
        invoiceByAgreementCall($this, ['intent' => IssueByAgreement::PREPARE, 'said' => null], 'call_prepare'),
        invoiceByAgreementCall($this, ['lines' => [invoiceByAgreementLine('Práce', 12000), invoiceByAgreementLine('Doprava', 500)]], 'call_issue'));
    $lines = CompanyContext::run($this->company->id, fn () => DB::table('document_lines')->orderBy('position')->pluck('name')->all());

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and($lines)->toBe(['Práce', 'Doprava'])
        // Na změny položek se u vystavené faktury ptát pozdě.
        ->and(invoiceByAgreementResult($model, 1))->toStartWith(CardByAgreement::REPORTED)
        ->and(invoiceByAgreementResult($model, 1))->not->toContain('Zápis změnil v konceptu')
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
});

it('co se změnilo proti tomu, co řemeslník viděl: karta čeká i na zopakované volání, po jeho další zprávě fakturu vystaví dohoda', function (array $seen, array $now, bool $vatPayer = false) {
    if ($vatPayer) {
        PriceList::vatPayer($this->company, true);
    }
    // Čas změny konceptu dává databáze (skutečné teď): tyhle zprávy jsou před ním, poslední až po něm.
    $day = fn (int $days): string => date('Y-m-d', time() + $days * 86400).' 10:00';
    Outbound::at($day(-1));
    invoiceByAgreementTurn($this, 'Připrav Novákovi fakturu.', invoiceByAgreementCall($this, ['intent' => IssueByAgreement::PREPARE, 'said' => null, 'lines' => $seen]));
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this, INVOICE_BY_AGREEMENT_SAID, invoiceByAgreementCall($this, ['lines' => $now], 'call_first'), invoiceByAgreementCall($this, ['lines' => $now], 'call_again'));

    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(invoiceByAgreementResult($model))->toContain(IssueByAgreement::LINES_CHANGED)
        ->and(invoiceByAgreementResult($model, 1))->toContain(IssueByAgreement::LINES_CHANGED);

    Outbound::at($day(1));
    invoiceByAgreementTurn($this, 'Ano, je to tak. Pošli to.', invoiceByAgreementCall($this, ['said' => 'Pošli to', 'lines' => $now], 'call_confirmed'));

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
})->with([
    'zmizelá položka' => [[invoiceByAgreementLine('Práce', 12000), invoiceByAgreementLine('Doprava', 500)], [invoiceByAgreementLine('Práce', 12000)]],
    'jiná cena' => [[invoiceByAgreementLine('Práce', 12000)], [invoiceByAgreementLine('Práce', 13000)]],
    'jiné množství' => [[invoiceByAgreementLine('Práce', 500, ['quantity' => '12', 'unit' => 'square_metre'])], [invoiceByAgreementLine('Práce', 500, ['quantity' => '14', 'unit' => 'square_metre'])]],
    'jiná jednotka' => [[invoiceByAgreementLine('Práce', 500, ['quantity' => '12', 'unit' => 'square_metre'])], [invoiceByAgreementLine('Práce', 500, ['quantity' => '12', 'unit' => 'metre'])]],
    'jiná sazba DPH' => [[invoiceByAgreementLine('Práce', 12000, ['vat_code' => 'standard'])], [invoiceByAgreementLine('Práce', 12000, ['vat_code' => 'reduced'])], true],
]);

it('z jedněch slov dohoda vystaví jen jednu fakturu, druhá čeká na řemeslníka', function () {
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this, INVOICE_BY_AGREEMENT_SAID, invoiceByAgreementCall($this), invoiceByAgreementCall($this, id: 'call_again'));

    expect(($this->invoices)())->toBe([Document::ISSUED, Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1)
        ->and(invoiceByAgreementResult($model, 1))->toContain(IssueByAgreement::ALREADY_ISSUED);
});

it('tah obnovený po rozhodnutí dohodou nad kartou, která už čekala: druhá faktura ani koncept nevznikne', function () {
    invoiceByAgreementTurn($this, INVOICE_BY_AGREEMENT_SAID, invoiceByAgreementCall($this, ['intent' => IssueByAgreement::PREPARE, 'said' => null]));
    ($this->agree)('person', $this->novak);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => INVOICE_BY_AGREEMENT_SAID]);
    $model = FakeModel::swap([invoiceByAgreementCall($this, id: 'call_issue'), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();

    TradesmanTurns::run($this->scene);
    Turns::drainEvents();

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(($this->card)()->status)->toBe(ProposalStatus::Answered)
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
});

it('zákaz psát domluvený mezi souhlasem dohodou a odesláním: faktura platí, zpráva neodejde a výsledek to řekne', function (string $scope) {
    ($this->agree)('person', $this->novak);
    CardOutcomeWaits::worker(fn () => Rules::agree($this->company, NeverInitiateKind::NAME, $scope, $scope === 'job' ? $this->job : $this->novak, Rules::COMPOSED, ['forbids' => true]));

    $model = invoiceByAgreementTurn($this);
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and(json_encode(end($turn)->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain('máme domluvené, že mu z vlastní iniciativy nepíšu');
})->with(['na člověku' => 'person', 'na zakázce faktury (#137)' => 'job']);

it('fakturu mimo dobu zpráv vystaví dohoda hned, zpráva zákazníkovi počká na její začátek a výsledek řekne kdy (#2549)', function () {
    ($this->agree)('person', $this->novak);
    Outbound::at('2026-11-26 20:00');

    $model = invoiceByAgreementTurn($this);
    [$message] = InvoiceMessages::sent($this->company);
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(Outbound::zulu($message->held_until))->toBe('2026-11-27 07:00')
        ->and(json_encode(end($turn)->messages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))->toContain('v pátek 27. listopadu v 8:00');
});

it('řemeslník zahajování zpráv vypnul: fakturu dohoda nevystaví, Bára ví proč a po Face ID se vystaví a pošle (#2549)', function () {
    ($this->agree)('person', $this->novak);
    expect(Outbound::window($this->company, [])->ok())->toBeTrue();

    $model = invoiceByAgreementTurn($this);
    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(($this->card)()->status)->toBe(ProposalStatus::Pending)
        ->and(($this->card)()->signatureRequest())->not->toBeNull()
        ->and(invoiceByAgreementResult($model))->toContain(sprintf(IssueByAgreement::HELD, IssueByAgreement::WRITING_OFF))
        ->and(InvoiceMessages::sent($this->company))->toBe([]);
    ($this->confirm)(($this->card)());

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
});

it('řemeslník zahajování zpráv vypnul a faktura zákazníkovi nejde (nemá kontakt): dohoda ji vystaví (#2549)', function () {
    ($this->agree)('person', $this->novak);
    CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->novak]));
    expect(Outbound::window($this->company, [])->ok())->toBeTrue();

    invoiceByAgreementTurn($this);

    expect(data_get(($this->card)()->payload, 'command.input.channel'))->toBeNull()
        ->and(($this->invoices)())->toBe([Document::ISSUED]);
});

it('„nikdy mu sama nepiš“ a povolení na zakázce faktury: dohoda fakturu vystaví a pošle, zpráva zakázku nese (#137)', function () {
    ($this->agree)('person', $this->novak);
    Rules::agree($this->company, NeverInitiateKind::NAME, 'person', $this->novak, Rules::COMPOSED, ['forbids' => true]);
    Rules::agree($this->company, NeverInitiateKind::NAME, 'job', $this->job, Rules::COMPOSED, ['forbids' => false]);

    invoiceByAgreementTurn($this);

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and(array_map(fn ($message) => $message->job_id, InvoiceMessages::sent($this->company)))->toBe([$this->job]);
});

it('dohoda odvolaná mezi souhlasem a vystavením fakturu nevystaví', function () {
    $agreed = ($this->agree)('person', $this->novak);
    CardOutcomeWaits::worker(fn () => ($this->agree)('person', $this->novak, AutonomyKind::ASK, $agreed));

    invoiceByAgreementTurn($this);
    $card = ($this->card)();

    expect(($this->invoices)())->toBe([Document::DRAFT])
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and([$card->status, $card->outcome])->toBe([ProposalStatus::Answered, SettlementOutcome::Failed]);
});

it('karta, která čekala už před dohodou: po dohodě ji vyřídí dohoda, druhá nevznikne', function () {
    invoiceByAgreementTurn($this);
    expect(($this->invoices)())->toBe([Document::DRAFT]);
    ($this->agree)('person', $this->novak);

    $model = invoiceByAgreementTurn($this);

    expect(invoiceByAgreementResult($model))->toStartWith(CardByAgreement::REPORTED)
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(($this->card)()->status)->toBe(ProposalStatus::Answered);
});

it('„Novákovi faktury vystavuj sama“: karta řekne, co se povolí, a po podpisu odejde další faktura bez něj', function () {
    TradesmanTurns::ask($this->scene, 'Novákovi faktury vystavuj sama.', [
        Reply::withToolCall('propose_rule', [
            'about_price_or_discount' => false, 'kind' => AutonomyKind::NAME, 'sentence' => 'Novákovi faktury vystavuj sama.',
            'scope' => 'person', 'scope_id' => Rules::knownPerson($this->novak), 'params' => ['level' => 'act', 'area' => 'money'],
        ], id: 'call_rule'),
        Reply::withText('Potvrď mi to.'),
    ]);
    Turns::drainEvents();
    $card = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', AgreeRuleCommand::NAME)->sole());
    ($this->confirm)($card);
    $this->travel(1)->minutes();

    invoiceByAgreementTurn($this);

    expect($card->requires_signature)->toBeTrue()
        ->and($card->payload['text'])->toContain('„Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.“ Platí pro: ')
        ->and(($this->invoices)())->toBe([Document::ISSUED])
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1);
});

it('důkaz pro nabídku samostatnosti (#264) je jen faktura, kterou řemeslník potvrdil sám a beze změny', function (Closure $issued, int $proves) {
    $issued($this);
    $streak = fn (string $scope, string $id): int => CompanyContext::run($this->company->id,
        fn () => count(app(ApprovalStreaks::class)->of(app(RuleKinds::class)->get(AutonomyKind::NAME), 'money', app(ScopeTypes::class)->get($scope), $id)));

    expect(($this->invoices)())->toBe([Document::ISSUED])
        ->and([$streak('person', $this->novak), $streak('company', $this->company->id), $streak('person', $this->scene->customerId)])->toBe([$proves, $proves, 0]);
})->with([
    'potvrdil ji sám' => [function (mixed $test): void {
        invoiceByAgreementTurn($test);
        ($test->confirm)(($test->card)());
    }, 1],
    'vystavila ji dohoda' => [function (mixed $test): void {
        ($test->agree)('company', null);
        invoiceByAgreementTurn($test);
    }, 0],
    'před potvrzením ji opravil' => [function (mixed $test): void {
        invoiceByAgreementTurn($test);
        $draft = CompanyContext::run($test->company->id, fn () => Document::query()->sole());
        invoiceByAgreementTurn($test, 'Práce je za 15 000.', invoiceByAgreementCall($test, ['invoice_id' => $draft->id, 'version' => $draft->version, 'job_id' => null, 'said' => 'Práce je za 15 000', 'lines' => [invoiceByAgreementLine('Práce', 15000)]], 'call_fixed'));
        ($test->confirm)(CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', IssueInvoiceCommand::NAME)->where('status', ProposalStatus::Pending)->sole()));
    }, 0],
]);
