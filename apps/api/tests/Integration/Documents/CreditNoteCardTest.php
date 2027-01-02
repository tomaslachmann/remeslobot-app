<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\AssignDocumentToJob;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Karta „Vystav dobropis“ (#54, část B1): dobropis se vystaví až po souhlasu řemeslníka s podpisem zařízení.
 * Exekutor návrhů je konzument logu, proto se skutečným commitem. Faktura z tabulky testů #54 má 15 130 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta „o hodinu víc“ (−650 Kč) | text „Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“ a poslat ho zákazníkovi SMS?“; do souhlasu nic nevystaví |
 * | souhlas s podpisem | dobropis −650 Kč vystavený s důvodem; podpis ověřen nad zprávou souhlasu; věta souhlasu „… zbývá zaplatit 14 480 Kč. Odkaz na něj odchází zákazníkovi SMS.“; odeslání zákazníkovi zkouší `CreditNoteSendTest` |
 * | platba 5 000 Kč mezi kartou a souhlasem | dobropis se vystaví; text karty zbytek k úhradě netvrdí, věta souhlasu řekne 9 480 Kč |
 * | faktura celá zaplacená, pak souhlas s dobropisem | věta souhlasu řekne přeplatek 650 Kč |
 * | koncept dobropisu se změní mezi kartou a souhlasem | nic se nevystaví, číslo z řady se nevezme, návrh failed |
 * | faktura bez zakázky přiřazená k zakázce mezi kartou a souhlasem (#1882) | dobropis jde s ní, nic se nevystaví; Bára dostane důvod |
 * | dvě karty na týž koncept, obě schválené | dobropis se vystaví jednou, druhý návrh failed |
 * | karta v místnosti jiného zákazníka, než je odběratel faktury | karta nevznikne |
 * | souhlas bez podpisu / s neplatným podpisem / odmítnutí | nic se nevystaví |
 * | jiný dobropis mezitím opravil celou položku | starý souhlas nic nevystaví, návrh skončí failed |
 * | vstup s polem navíc, bez kanálu, s neznámým kanálem, s kanálem i důvodem neodeslání, bez kanálu s neznámým důvodem, bez důvodu, špatné opravy, cizí koncept, jiná verze, faktura místo konceptu, koncept faktury, prázdný důvod, jiná částka, oprava přes fakturu | karta nevznikne s kódem odmítnutí vystavení |
 * | text, který neříká vstup | karta nevznikne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    AcceptSignatures::$messages = [];
    $this->company = Companies::create('Hájek');
    $this->invoice = CreditNotes::invoice($this->company);
    $this->credit = CreditNotes::draft($this->company, $this->invoice);
    $this->room = CreditNotes::room($this->company, $this->invoice);
    $this->card = fn (array $input = []): string => Proposals::approval($this->company, $this->room, CreditNotes::card($this->credit, $input), text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
});

it('návrh nic nevystaví; souhlas s podpisem vystaví dobropis −650 Kč a podpis se ověřuje nad souhlasem', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $raised = Proposals::load($company, $proposal);

    expect($raised->requires_signature)->toBeTrue()
        ->and($raised->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“ a poslat ho zákazníkovi SMS?')
        ->and(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT);

    CreditNotes::approveCard($company, $proposal);
    $document = DocumentDrafts::load($company, $this->credit);

    expect([$document->state, $document->totals['payable'] ?? null, $document->correction_reason])->toBe([Document::ISSUED, -65000, CreditNotes::REASON])
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Dobropis D'.DiscountedInvoices::number($this->company, 1).' k faktuře 2026000001 je vystavený, zbývá zaplatit 14 480 Kč. Odkaz na něj odchází zákazníkovi SMS.')
        // Souhlas i vystavení ověří podpis nad touž zprávou souhlasu, ne nad obsahem akce.
        ->and(AcceptSignatures::$messages)->toBe(array_fill(0, 2, ProposalSignature::message($company->id, $proposal, $raised->payload_hash, ['decision' => 'approve', 'send_at' => 'now'])));
});

it('platba mezi kartou a souhlasem: dobropis se vystaví, text karty zbytek k úhradě netvrdí a věta souhlasu ho řekne z vystavení', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $paid = CompanyActions::run($company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));

    CreditNotes::approveCard($company, $proposal);

    expect($paid->ok())->toBeTrue()
        ->and(Proposals::load($company, $proposal)->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“ a poslat ho zákazníkovi SMS?')
        ->and(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::ISSUED)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Dobropis D'.DiscountedInvoices::number($this->company, 1).' k faktuře 2026000001 je vystavený, zbývá zaplatit 9 480 Kč. Odkaz na něj odchází zákazníkovi SMS.');
});

it('faktura celá zaplacená a pak dobropisovaná: věta souhlasu řekne přeplatek', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $paid = CompanyActions::run($company, new RecordManualPayment($this->invoice, 1513000), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));

    CreditNotes::approveCard($company, $proposal);

    expect($paid->ok())->toBeTrue()
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Dobropis D'.DiscountedInvoices::number($this->company, 1).' k faktuře 2026000001 je vystavený, zákazník už zaplatil o 650 Kč víc. Odkaz na něj odchází zákazníkovi SMS.');
});

it('koncept změněný mezi kartou a souhlasem: nic se nevystaví, číslo z řady se nevezme a návrh skončí failed', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    CompanyActions::run($company, new RunStatement('update documents set version = version + 1 where id = ?', [$this->credit]));

    CreditNotes::approveCard($company, $proposal);
    $next = CreditNotes::issue($company, $this->invoice, [CreditNotes::quantity(2, '1')], -65000);

    expect(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(DocumentDrafts::load($company, (string) $next->data['document_id'])->number)->toBe(1);
});

it('faktura bez zakázky přiřazená k zakázce mezi kartou a souhlasem: nic se nevystaví a Bára dostane důvod (#1882)', function () {
    $company = $this->company;
    $job = (string) DocumentDrafts::load($company, $this->invoice)->job_id;
    $person = (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', $job)->value('customer_person_id'));
    PersonDocuments::move($company, $this->invoice, $person);
    PersonDocuments::move($company, $this->credit, $person);
    $proposal = ($this->card)();

    $assigned = CompanyActions::run($company, new AssignDocumentToJob($this->invoice, $job));
    CreditNotes::approveCard($company, $proposal);

    expect($assigned->ok())->toBeTrue()
        ->and(DocumentDrafts::load($company, $this->credit)->only(['state', 'job_id']))->toBe(['state' => Document::DRAFT, 'job_id' => $job])
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('dvě karty na týž koncept, obě schválené: dobropis se vystaví jednou', function () {
    $company = $this->company;
    [$first, $second] = [($this->card)(), ($this->card)()];

    CreditNotes::approveCard($company, $first);
    CreditNotes::approveCard($company, $second);

    expect(CompanyContext::run($company->id, fn () => Document::query()->where('original_document_id', $this->invoice)->where('state', Document::ISSUED)->count()))->toBe(1)
        ->and([Proposals::load($company, $first)->outcome, Proposals::load($company, $second)->outcome])->toBe([SettlementOutcome::Approved, SettlementOutcome::Failed]);
});

it('karta v místnosti jiného zákazníka, než je odběratel faktury, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['command' => CreditNotes::card($this->credit)], Proposals::room($this->company));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('souhlas bez podpisu nebo s neplatným podpisem dobropis nevystaví', function (?string $signature) {
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal, $signature);

    expect(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::DRAFT);
})->with(['bez podpisu' => [null], 'neplatný podpis' => ['forged']]);

it('odmítnutý návrh dobropis nevystaví', function () {
    $company = $this->company;
    $proposal = ($this->card)();

    Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    expect(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Declined);
});

it('když mezitím jiný dobropis opravil celou položku, starý souhlas nic nevystaví a návrh skončí failed', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    CreditNotes::issue($company, $this->invoice, [CreditNotes::quantity(2, '8')], -520000);

    CreditNotes::approveCard($company, $proposal);

    expect(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Failed);
});

it('neproveditelná karta nevznikne', function (Closure $input, string $code) {
    $company = $this->company;
    $other = Companies::create('Svoboda');
    $foreign = CreditNotes::draft($other, CreditNotes::invoice($other));
    $command = CreditNotes::card($this->credit);
    $command['input'] = $input($command['input'], $company, $this->invoice, $foreign);

    $result = Proposals::raise($company, 'approval', ['command' => $command], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'send' => true], 'invalid_payload'],
    'chybí kanál' => [fn (array $input) => array_diff_key($input, ['channel' => 1]), 'invalid_payload'],
    'neznámý kanál' => [fn (array $input) => [...$input, 'channel' => 'pigeon'], 'invalid_payload'],
    'kanál i důvod neodeslání' => [fn (array $input) => [...$input, 'preview' => ['unsent' => 'no_contact']], 'invalid_payload'],
    'bez kanálu s neznámým důvodem' => [fn (array $input) => [...$input, 'channel' => null, 'preview' => ['unsent' => 'busy']], 'invalid_payload'],
    'bez kanálu i důvodu' => [fn (array $input) => [...$input, 'channel' => null], 'invalid_payload'],
    'náhled s polem navíc' => [fn (array $input) => [...$input, 'preview' => ['unsent' => null, 'buyer' => []]], 'invalid_payload'],
    'náhled není objekt' => [fn (array $input) => [...$input, 'preview' => 'no_contact'], 'invalid_payload'],
    'chybí důvod' => [fn (array $input) => array_diff_key($input, ['reason' => 1]), 'invalid_payload'],
    'částka textem' => [fn (array $input) => [...$input, 'payable' => '-650'], 'invalid_payload'],
    'opravy nejsou seznam' => [fn (array $input) => [...$input, 'corrections' => ['line' => 2, 'quantity' => '1']], 'invalid_payload'],
    'prázdné opravy' => [fn (array $input) => [...$input, 'corrections' => []], 'invalid_payload'],
    'oprava s polem navíc' => [fn (array $input) => [...$input, 'corrections' => [[...CreditNotes::quantity(2, '1'), 'price' => 1]]], 'invalid_payload'],
    'částka s neznámým významem DPH' => [fn (array $input) => [...$input, 'corrections' => [[...CreditNotes::amount(2, 100), 'amount_vat' => 'with_vat']]], 'invalid_payload'],
    'oprava bez položky' => [fn (array $input) => [...$input, 'corrections' => [['quantity' => '1']]], 'invalid_payload'],
    'položka 0' => [fn (array $input) => [...$input, 'corrections' => [CreditNotes::quantity(0, '1')]], 'invalid_payload'],
    'množství číslem' => [fn (array $input) => [...$input, 'corrections' => [['line' => 2, 'quantity' => 1]]], 'invalid_payload'],
    'koncept cizí firmy' => [fn (array $input, Company $company, string $invoice, string $foreign) => [...$input, 'document_id' => $foreign], 'invalid_payload'],
    'jiná verze konceptu' => [fn (array $input) => [...$input, 'expected_version' => 2], 'stale_version'],
    'vystavená faktura místo konceptu dobropisu' => [fn (array $input, Company $company, string $invoice) => [...$input, 'document_id' => $invoice, 'expected_version' => DocumentDrafts::load($company, $invoice)->version], 'document_already_issued'],
    'koncept faktury' => [fn (array $input, Company $company) => [...$input, 'document_id' => DocumentDrafts::create($company)], 'not_corrective_document'],
    'prázdný důvod' => [fn (array $input) => [...$input, 'reason' => "  \n"], 'missing_correction_reason'],
    'jiná částka, než vyjde' => [fn (array $input) => [...$input, 'payable' => -60000], 'total_changed'],
    'oprava přes fakturu' => [fn (array $input) => [...$input, 'corrections' => [CreditNotes::quantity(2, '9')], 'payable' => -585000], 'credit_exceeds_invoice'],
]);

it('karta s textem, který neodpovídá vstupu, nevznikne', function (string $text) {
    $result = Proposals::raise($this->company, 'approval', ['text' => $text, 'command' => CreditNotes::card($this->credit)], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload');
})->with([
    'jiná částka' => ['Vystavit dobropis na -65 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“?'],
    'jiný důvod' => ['Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Sleva.“?'],
    'se zbytkem k úhradě' => ['Vystavit dobropis na -650 Kč k faktuře 2026000001 (Jan Novák) s důvodem opravy „Účtováno o hodinu víc.“? K úhradě pak zbude 14 480 Kč.'],
]);

it('příkaz karty je v registru pod svým jménem a vždy žádá podpis', function () {
    expect(app(IssueCreditNoteCommand::class)->name())->toBe('issue_credit_note')
        ->and(app(IssueCreditNoteCommand::class)->requiresSignature())->toBeTrue();
});
