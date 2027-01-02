<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteSending;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteTarget;
use App\Domain\Assistant\Tools\ProposeCreditNote\InvoiceLines;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\ProposeCreditNote\SaidCorrections;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Document;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Documents\Issuing;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Dobropis z věty řemeslníka (#54, B2) přes šev tahu s fake modelem: Bára zavolá `propose_credit_note`, nejdřív bez
 * oprav pro výpis položek faktury, pak s opravou. Z volání vznikne koncept dobropisu a karta `issue_credit_note`;
 * dobropis se vystaví až po souhlasu s podpisem. Že model pozná položku a o kolik, měří eval. Faktura z tabulky
 * testů #54 má 15 130 Kč (pokládka 9 930 Kč paušálem a 8 h práce po 650 Kč).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „U Svobody jsem účtoval o hodinu víc“, Bára pošle opravy null | výpis položek faktury (úspěch, ne chyba), žádný koncept ani karta |
 * | Bára pošle opravu položky 2 o 1 h s důvodem | koncept dobropisu a karta „Vystavit dobropis na -650 Kč … a poslat ho zákazníkovi SMS?“, výsledek nese částku -650 Kč a že po souhlasu odejde SMS (#1447); nic se nevystaví, ani s povolenou oblastí |
 * | řemeslník kartu schválí s podpisem | vystaví se dobropis −650 Kč s důvodem |
 * | Bára pošle jinou opravu, než čeká na kartě | stará karta se stáhne, nová je nad týmž konceptem; Bára dostane opravy nahrazené karty |
 * | plátce, ceny bez DPH, o hodinu víc | výpis řekne „ceny bez DPH“, karta i výsledek -786,50 Kč (s DPH) |
 * | „o hodinu víc“, pak „a ještě sleva 500 na pokládku“ | druhá karta nahradí první, Bára dostane „položka 2 o 1 h“; výpis řekne, co na kartě čeká |
 * | k faktuře už je dobropis za 1 h | výpis „po dobropisech zbývá 7 h za 4 550 Kč“ a pokyn říct to řemeslníkovi |
 * | faktura celá opravená dobropisy | výpis i oprava: „další dobropis k ní nejde“ |
 * | faktura se slevou (#2563) | výpis jmenuje řádek slevy a řekne, že ho Bára neposílá; „o 4 h míň“ vrátí i půlku slevy (−2 350 Kč); jen slevu ani víc, než je po slevě, vrátit nejde |
 * | jediná faktura, neznámé číslo | „faktura … mezi vystavenými není, vystavené jsou: …“ |
 * | faktura na člověka bez zakázky, volání s `person_id` | koncept a karta dobropisu na téhož člověka (#1904) |
 * | bez `job_id` i `person_id`, nebo člověk jiné firmy | rada poslat zakázku nebo zákazníka, nic nevznikne |
 * | plátce s cenami bez DPH, „vrať mu 500“ / „500 bez DPH“ | -500 Kč / -605 Kč (`amount_vat`), výpis po dobropisu řekne, kolik jde vrátit za zbytek |
 * | obnovený tah po schválení karty, která opravila celou položku | výsledek karty, žádné nové ověření oprav |
 * | obnovený tah u plátce, před schválením i po vystavení | částka „-786,50 Kč s DPH“ jako na hlavní cestě; po vystavení bez věty, kudy dobropis odejde |
 * | druhé volání pošle starou i novou opravu | nová karta s oběma, bez poznámky o opravách nahrazené karty |
 * | oprava přes fakturu / bez důvodu | karta ani koncept nevznikne, Bára dostane důvod |
 * | faktura zakázky jen v konceptu | rada opravit ji přímo, dobropis netřeba |
 * | zakázka bez faktury | rada, že není co opravovat |
 * | dvě vystavené faktury bez čísla / s číslem | Bára se zeptá kterou / karta k té s číslem |
 * | zakázka s fakturou a vystaveným dobropisem | karta k faktuře bez ptaní |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    // Zákazník scény ze SMS nemá jméno a doklad bez jména odběratele nejde vystavit.
    $this->job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání nebo z paměti nástrojů (ToolMemoryMoneyTest), test ten krok vynechává');
    $this->issueInvoice = function (): string {
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        GoldenDocuments::issue($this->scene->company, $id, CreditNotes::INVOICE);

        return $id;
    };
    // Řemeslník napíše větu a Bára zavolá nástroj s každým vstupem; vrátí výsledky nástroje [text, chyba].
    $this->call = function (array ...$inputs): array {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(ProposeCreditNoteTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'corrections' => null, 'reason' => CreditNotes::REASON, ...$input], id: "call_credit_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'U Svobody jsem účtoval o hodinu víc.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [IssueCreditNoteCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true), 'hash' => $card->payload_hash])->all());
    $this->credits = fn (): array => CompanyContext::run($this->scene->company->id, fn () => Document::query()->whereNotNull('original_document_id')->get(['id', 'state'])->map(fn (Document $document) => $document->state)->all());
    // Řemeslník kartu schválí skutečným klíčem zařízení: souhlas i vystavení ověří tentýž podpis zprávy souhlasu.
    $this->approve = function (array $card): void {
        $answer = SendAt::tapped($this->scene->company, $card['id'], ['decision' => 'approve']);
        $signature = DeviceKey::registeredFor($this->scene->workerId)->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], $answer));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], $answer, new DeviceSignature($card['hash'], $signature));
        Turns::drainEvents();
    };
    // Zákazník zakázky píše SMS: Bára se dozví, že dobropis po souhlasu odejde SMS (#1447).
    $this->sends = sprintf(CreditNoteSending::SENDS, 'SMS');
    $this->pending = fn (string $amount): string => ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, $amount, '').$this->sends;
    // Plátce s cenami bez DPH a sazbou 21 %: 8 h práce po 650 Kč.
    $this->payerInvoice = function (): void {
        CompanyActions::run($this->scene->company, new RunStatement("update companies set dic = 'CZ12345678', vat_payer = true where id = ?", [$this->scene->company->id]));
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        $line = ['description' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => 65000, 'vat_mode' => 'standard', 'vat_code' => 'standard'];
        GoldenDocuments::issue($this->scene->company, $id, [...GoldenTotals::all()['payer-net']['input'], 'lines' => [$line]]);
    };
    // Volání nástroje mimo tah s pevným klíčem: opakované volání je obnovený tah.
    $this->direct = function (array $corrections): Closure {
        $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
        $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
        $call = new ToolCall('call_restored', ProposeCreditNoteTool::NAME, (string) json_encode(['job_id' => $this->job, 'document_number' => null, 'corrections' => $corrections, 'reason' => CreditNotes::REASON]));

        return function () use ($call, $run): ToolOutcome {
            $outcome = app(ProposeCreditNoteTool::class)->run($call, $run);
            Turns::drainEvents();

            return $outcome;
        };
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('bez oprav Bára dostane položky faktury a nic nevznikne', function () {
    $invoice = ($this->issueInvoice)();

    expect(($this->call)([])[0])->toBe([sprintf(InvoiceLines::LISTING, '2026000001', '', '1. Pokládka podlahy, 1 paušál × 9 930 Kč; 2. Práce, 8 h × 650 Kč', '', ''), false])
        ->and(($this->cards)())->toBe([])
        ->and(($this->credits)())->toBe([])
        ->and($invoice)->toBeString();
});

it('faktura se slevou: Bára posílá jen položky a slevu vrátí poměrně kód; výpis řekne, jak na to a co zbývá', function () {
    $company = $this->scene->company;
    Issuing::bankAccount($company);
    DocumentDrafts::withDocumentDetails($company);
    $content = new QuoteContent([new QuoteLine('Práce', '8.000', Unit::Hour, 65000, 'non_payer', null, 'said')], 'net', (string) $company->today(), null, discounts: [new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $invoice = DiscountedInvoices::issue($company, DiscountedInvoices::draft($company, DiscountedInvoices::acceptedQuote($company, $this->job, $content)));
    $advice = ' Faktura má řádky slevy (záporná cena). Do oprav je neposílej: quantity vrátí cenu po slevě, nástroj slevu poměrně dopočítá; amount vrátí přesně tu částku, kterou pošleš, nejvýš cenu položky po slevě. Celou fakturu vrátíš tak, že pošleš všechny ostatní položky celé.';

    [$listing, $discount, $over, $half] = ($this->call)(
        [],
        ['corrections' => [['line' => 2, 'quantity' => '1', 'amount' => null, 'amount_vat' => null]]],
        ['corrections' => [['line' => 1, 'quantity' => null, 'amount' => 4701, 'amount_vat' => null]]],
        ['corrections' => [['line' => 1, 'quantity' => '4', 'amount' => null, 'amount_vat' => null]]],
    );

    expect($listing)->toBe([sprintf(InvoiceLines::LISTING, DiscountedInvoices::number($company, 1), '', '1. Práce, 8 h × 650 Kč; 2. Sleva 500 Kč, 1 paušál × -500 Kč', '', '').$advice, false])
        ->and($discount)->toBe([CreditNoteTarget::NOT_PROPOSED.'Dobropis musí částku faktury snížit.'.$advice, true])
        ->and($over)->toBe([CreditNoteTarget::NOT_PROPOSED.'Dobropis by vrátil víc, než kolik je na faktuře po slevě.'.$advice, true])
        // 4 h po 650 Kč a půlka slevy 500 Kč: −2 600 + 250.
        ->and($half)->toBe([($this->pending)('-2 350 Kč'), false]);

    expect(CreditNotes::issue($company, $invoice->id, [CreditNotes::quantity(1, '4')], -235000)->ok())->toBeTrue();
    [[$after]] = ($this->call)([]);

    expect($after)->toContain('1. Práce, 8 h × 650 Kč, po dobropisech zbývá 4 h za 2 600 Kč (amount za všechno, co zbývá: 2 350 Kč); 2. Sleva 500 Kč, 1 paušál × -500 Kč, po dobropisech zbývá 1 paušál za -250 Kč.');
});

it('s opravou vznikne koncept a karta, nic se nevystaví ani s povolenou oblastí; souhlas s podpisem vystaví −650 Kč', function (bool $granted) {
    GrantedAreas::install($granted);
    ($this->issueInvoice)();

    $results = ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);
    [$card] = ($this->cards)();

    expect($results[0])->toBe([($this->pending)('-650 Kč'), false])
        ->and($card['payload']['text'])->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“ a poslat ho zákazníkovi SMS?')
        ->and([$card['payload']['command']['input']['payable'], $card['payload']['command']['input']['channel'], $card['payload']['command']['input']['preview']])->toBe([-65000, 'sms', ['unsent' => null]])
        ->and(($this->credits)())->toBe([Document::DRAFT]);

    ($this->approve)($card);

    expect(($this->credits)())->toBe([Document::ISSUED]);
})->with(['bez povolení' => [false], 's povolenou oblastí' => [true]]);

it('jiná oprava nahradí čekající kartu nad týmž konceptem a Bára dostane opravy nahrazené karty', function () {
    ($this->issueInvoice)();
    ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);

    [$result] = ($this->call)(['corrections' => [CreditNotes::quantity(2, '2')]]);
    [$old, $new] = ($this->cards)();

    expect($result)->toBe([ProposeDecision::PENDING.' '.CommandCards::REPLACED.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-1 300 Kč', '').$this->sends.sprintf(ProposeCreditNoteTool::REPLACED, 'položka 2 o 1 h'), false])
        ->and([$old['status'], $new['status']])->toBe(['withdrawn', 'pending'])
        ->and($new['payload']['command']['input']['payable'])->toBe(-130000)
        ->and($new['payload']['command']['input']['document_id'])->toBe($old['payload']['command']['input']['document_id'])
        ->and(($this->credits)())->toBe([Document::DRAFT]);
});

it('neproveditelný dobropis kartu ani koncept nezaloží a Bára dostane důvod', function (array $input, string $said) {
    ($this->issueInvoice)();

    [[$text, $error]] = ($this->call)($input);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(CreditNoteTarget::NOT_PROPOSED)
        ->and($text)->toContain($said)
        ->and(($this->cards)())->toBe([])
        ->and(($this->credits)())->toBe([]);
})->with([
    'oprava přes fakturu' => [['corrections' => [CreditNotes::quantity(2, '9')]], 'víc, než je na položce faktury'],
    'bez důvodu' => [['corrections' => [CreditNotes::quantity(2, '1')], 'reason' => ' '], 'důvod'],
]);

it('faktura v konceptu se opraví přímo a zakázka bez faktury nemá co opravovat', function (bool $draft, string $said) {
    if ($draft) {
        DocumentDrafts::create($this->scene->company, job: $this->job);
    }

    expect(($this->call)([])[0])->toBe([$said, true])
        ->and(($this->cards)())->toBe([]);
})->with([
    'faktura v konceptu' => [true, CreditNoteTarget::DRAFT],
    'bez faktury' => [false, CreditNoteTarget::NO_INVOICE.JobDocumentChoice::PERSON_HINT],
]);

it('se dvěma fakturami se Bára zeptá kterou; s číslem vznikne karta k ní', function () {
    ($this->issueInvoice)();
    ($this->issueInvoice)();

    $results = ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]], ['corrections' => [CreditNotes::quantity(2, '1')], 'document_number' => '2026000002']);
    [$card] = ($this->cards)();

    expect($results[0])->toBe([sprintf(CreditNoteTarget::WHICH, '2026000001 (15 130 Kč), 2026000002 (15 130 Kč)'), true])
        ->and($results[1])->toBe([($this->pending)('-650 Kč'), false])
        ->and($card['payload']['text'])->toContain('k faktuře 2026000002');
});

it('vystavený dobropis zakázky není další faktura: karta vznikne k faktuře bez ptaní', function () {
    $invoice = ($this->issueInvoice)();
    expect(CreditNotes::issue($this->scene->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();

    expect(($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]])[0])->toBe([($this->pending)('-650 Kč'), false]);
});

it('plátce s cenami bez DPH: výpis řekne základ cen, karta i výsledek nesou částku s DPH spočítanou kódem', function () {
    ($this->payerInvoice)();

    [$listing, $proposed] = ($this->call)([], ['corrections' => [CreditNotes::quantity(1, '1')]]);
    [$card] = ($this->cards)();

    expect($listing)->toBe([sprintf(InvoiceLines::LISTING, '2026000001', ' (ceny bez DPH)', '1. Práce, 8 h × 650 Kč', '', ''), false])
        ->and($proposed)->toBe([ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-786,50 Kč', ' s DPH').$this->sends, false])
        ->and($card['payload']['text'])->toStartWith('Vystavit dobropis na -786,50 Kč k faktuře 2026000001');
});

it('druhá oprava jiné položky ve druhé zprávě: Bára dostane opravy nahrazené karty a výpis řekne, co na kartě čeká', function () {
    ($this->issueInvoice)();
    ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);

    [$replaced, $listing] = ($this->call)(['corrections' => [CreditNotes::amount(1, 500)]], []);

    expect($replaced[0])->toEndWith(sprintf(ProposeCreditNoteTool::REPLACED, 'položka 2 o 1 h'))
        ->and($listing)->toBe([sprintf(InvoiceLines::LISTING, '2026000001', '', '1. Pokládka podlahy, 1 paušál × 9 930 Kč; 2. Práce, 8 h × 650 Kč', '', sprintf(InvoiceLines::WAITING, 'položka 1 vrátit 500 Kč')), false])
        ->and(array_column(($this->cards)(), 'status'))->toBe(['withdrawn', 'pending']);
});

it('po dřívějším dobropisu výpis řekne, co z položky zbývá, a Báře řekne, ať to řemeslníkovi zmíní', function () {
    $invoice = ($this->issueInvoice)();
    expect(CreditNotes::issue($this->scene->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();

    expect(($this->call)([])[0])->toBe([sprintf(InvoiceLines::LISTING, '2026000001', '', '1. Pokládka podlahy, 1 paušál × 9 930 Kč; 2. Práce, 8 h × 650 Kč, po dobropisech zbývá 7 h za 4 550 Kč', sprintf(InvoiceLines::CREDITED, '-650 Kč'), ''), false]);
});

it('faktura celá opravená dobropisy: výpis i oprava řeknou, že další dobropis nejde', function () {
    $invoice = ($this->issueInvoice)();
    expect(CreditNotes::issue($this->scene->company, $invoice, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000)->ok())->toBeTrue();
    $exhausted = sprintf(InvoiceLines::EXHAUSTED, '2026000001', '-15 130 Kč');

    expect(($this->call)([], ['corrections' => [CreditNotes::quantity(2, '1')]]))->toBe([[$exhausted, true], [$exhausted, true]])
        ->and(($this->cards)())->toBe([]);
});

it('jediná faktura a číslo, které u zakázky není: Bára se dozví, které faktury vystavené jsou', function () {
    ($this->issueInvoice)();

    expect(($this->call)(['corrections' => [CreditNotes::quantity(2, '1')], 'document_number' => '2026000009'])[0])
        ->toBe([sprintf(CreditNoteTarget::UNKNOWN, '2026000009', '2026000001 (15 130 Kč)'), true]);
});

it('obnovený tah vrátí založenou kartu dřív, než znovu ověří opravy proti mezitím vystavenému dobropisu', function () {
    ($this->issueInvoice)();
    $call = ($this->direct)([CreditNotes::quantity(2, '8')]);

    $first = $call();
    ($this->approve)(($this->cards)()[0]);
    $again = $call();

    // Po vystavení bez věty, kudy dobropis odejde (review #1942 L3).
    expect([$again->text, $again->isError, $again->proposalId])->toBe([ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-5 200 Kč', ''), false, $first->proposalId])
        ->and($first->text)->toBe(($this->pending)('-5 200 Kč'))
        ->and(($this->credits)())->toBe([Document::ISSUED]);
});

it('obnovený tah u plátce řekne částku s DPH jako hlavní cesta, před schválením i po vystavení', function () {
    ($this->payerInvoice)();
    $call = ($this->direct)([CreditNotes::quantity(1, '1')]);

    $first = $call();
    $waiting = $call();
    ($this->approve)(($this->cards)()[0]);
    $issued = $call();

    expect($first->text)->toBe(ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-786,50 Kč', ' s DPH').$this->sends)
        ->and($waiting->text)->toBe($first->text)
        // Po vystavení Bára neslyší „dokud neschválí, neříkej, že odešel“ (review #1942 L3).
        ->and($issued->text)->toBe(ProposeDecision::PENDING.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-786,50 Kč', ' s DPH'));
});

it('druhé volání se všemi opravami: Bára nedostane opravy nahrazené karty, protože v nové jsou', function () {
    ($this->issueInvoice)();
    ($this->call)(['corrections' => [CreditNotes::quantity(2, '1')]]);

    [$result] = ($this->call)(['corrections' => [CreditNotes::amount(1, 500), CreditNotes::quantity(2, '1.000')]]);

    expect($result)->toBe([ProposeDecision::PENDING.' '.CommandCards::REPLACED.' '.sprintf(ProposeCreditNoteTool::AMOUNT, '-1 150 Kč', '').$this->sends, false])
        ->and(array_column(($this->cards)(), 'status'))->toBe(['withdrawn', 'pending']);
});

it('faktura na člověka bez zakázky: cíl se najde přes person_id a koncept dobropisu patří témuž člověku (#1885, #1904)', function () {
    $id = ($this->issueInvoice)();
    $person = People::create($this->scene->company, 'Petr Svoboda', '+420777100300');
    PersonDocuments::move($this->scene->company, $id, $person);
    BlindFake::knows($person, 'zákazník z přípravy testu; v rozhovoru ho Bára má z hledání, test ten krok vynechává');

    [$result] = ($this->call)(['job_id' => null, 'person_id' => $person, 'corrections' => [CreditNotes::quantity(2, '1')]]);
    [$card] = ($this->cards)();
    $draft = CompanyContext::run($this->scene->company->id, fn () => Document::query()->findOrFail($card['payload']['command']['input']['document_id']));

    expect($result)->toBe([($this->pending)('-650 Kč'), false])
        ->and($draft->only(['job_id', 'person_id', 'original_document_id', 'state']))->toBe(['job_id' => null, 'person_id' => $person, 'original_document_id' => $id, 'state' => Document::DRAFT])
        ->and(($this->credits)())->toBe([Document::DRAFT]);
});

it('bez zakázky i bez zákazníka, nebo se zákazníkem jiné firmy: Bára se dozví, ať pošle job_id nebo person_id, nic nevznikne', function (bool $foreign) {
    ($this->issueInvoice)();
    $person = $foreign ? People::create(Companies::create('Malíři'), 'Petr Svoboda', '+420777100301') : null;
    if ($person !== null) {
        BlindFake::knows($person, 'člověk cizí firmy z přípravy testu');
    }

    expect(($this->call)(['job_id' => null, 'person_id' => $person, 'corrections' => [CreditNotes::quantity(2, '1')]])[0])->toBe([CreditNoteTarget::NO_OWNER, true])
        ->and(($this->cards)())->toBe([])
        ->and(($this->credits)())->toBe([]);
})->with(['nikdo' => [false], 'cizí firma' => [true]]);

it('plátce, ceny bez DPH: „vrať mu 500“ je 500 Kč s DPH, 605 Kč jen s výslovným „bez DPH“; výpis pak řekne, kolik jde vrátit za zbytek', function () {
    $company = $this->scene->company;
    $id = DocumentDrafts::create($company, job: $this->job);
    GoldenDocuments::issue($company, $id, [...GoldenTotals::all()['payer-net']['input'], 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'vat_mode' => 'standard', 'vat_code' => 'standard']]]);
    $said = ['line' => 1, 'quantity' => null, 'amount' => 500, 'amount_vat' => null];

    [$gross, $net, $waiting] = ($this->call)(
        ['corrections' => [[...$said, 'amount_vat' => null]]],
        ['corrections' => [[...$said, 'amount_vat' => 'without_vat']]],
        [],
    );
    expect(CreditNotes::issue($company, $id, [CreditNotes::amount(1, 50000)], -50000)->ok())->toBeTrue();
    [[$after]] = ($this->call)([]);

    expect(array_map(fn (array $card) => $card['payload']['command']['input']['payable'], ($this->cards)()))->toBe([-50000, -60500])
        ->and($gross[0])->toContain('-500 Kč')
        // Táž částka v jiném významu je jiná oprava: Bára se dozví, co karta nahradila.
        ->and($net[0])->toContain('-605 Kč')->toContain('položka 1 vrátit 500 Kč.')
        ->and($waiting[0])->toContain('položka 1 vrátit 500 Kč bez DPH')
        // Pokládka 9 930 Kč bez DPH je 12 015,30 Kč.
        ->and($after)->toContain('(amount za všechno, co zbývá: 11 515,30 Kč)');
});

it('sleva z položky jako číslo, jak zní (#2068): na kartě v haléřích; neplatná částka kartu ani koncept nezaloží', function (mixed $said, ?int $card, ?string $payable, ?string $refusal = null) {
    ($this->issueInvoice)();

    [$result] = ($this->call)(['corrections' => [['line' => 1, 'quantity' => null, 'amount' => $said, 'amount_vat' => null]]]);
    $cards = ($this->cards)();

    expect($result)->toBe($card === null ? [$refusal, true] : [($this->pending)($payable), false])
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['corrections'][0]['amount'], $cards))->toBe($card === null ? [] : [$card])
        ->and(($this->credits)())->toBe($card === null ? [] : [Document::DRAFT]);
})->with([
    '500 Kč jako 500' => [500, 50000, '-500 Kč'],
    '500,50 Kč jako 500.5' => [500.5, 50050, '-500,50 Kč'],
    // Nulu (schéma už nemá minimum) zastaví obsah dobropisu, ne tiché „bez slevy“.
    'nula' => [0, null, null, CreditNoteTarget::NOT_PROPOSED.'Oprava musí částku položky snížit.'],
    'záporná' => [-500, null, null, SaidCorrections::INVALID_AMOUNT],
    // Text zastaví už kontrola schématu v bráně, i ta je chyba.
    'text místo čísla' => ['500', null, null, ToolInputStep::INVALID_INPUT.' /corrections/0/amount: The data (string) must match the type: number, null'],
    'víc než dvě desetinná místa' => [500.555, null, null, SaidCorrections::INVALID_AMOUNT],
]);
