<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Karta „Vystav dobropis“ (#54, část B1): dobropis se vystaví až po souhlasu řemeslníka s podpisem zařízení.
 * Exekutor návrhů je konzument logu, proto se skutečným commitem. Faktura z tabulky testů #54 má 15 130 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | karta „o hodinu víc“ (−650 Kč) | text „Vystavit dobropis na -650 Kč k faktuře 2026000001? Důvod opravy: „Účtováno o hodinu víc.“ K úhradě pak zbude 14 480 Kč.“; do souhlasu nic nevystaví |
 * | souhlas s podpisem | dobropis −650 Kč vystavený s důvodem; podpis ověřen nad zprávou souhlasu |
 * | po zaplacení 5 000 Kč | text řekne „zbude 9 480 Kč“ |
 * | souhlas bez podpisu / s neplatným podpisem / odmítnutí | nic se nevystaví |
 * | jiný dobropis mezitím opravil celou položku | starý souhlas nic nevystaví, návrh skončí failed |
 * | vstup s polem navíc, bez důvodu, špatné opravy, cizí koncept, jiná verze, faktura místo konceptu, koncept faktury, prázdný důvod, jiná částka, oprava přes fakturu | karta nevznikne s kódem odmítnutí vystavení |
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
});

it('návrh nic nevystaví; souhlas s podpisem vystaví dobropis −650 Kč a podpis se ověřuje nad souhlasem', function () {
    $company = $this->company;
    $proposal = Proposals::approval($company, Proposals::room($company), CreditNotes::card($this->credit), text: null);
    $raised = Proposals::load($company, $proposal);

    expect($raised->requires_signature)->toBeTrue()
        ->and($raised->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001? Důvod opravy: „Účtováno o hodinu víc.“ K úhradě pak zbude 14 480 Kč.')
        ->and(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT);

    CreditNotes::approveCard($company, $proposal);
    $document = DocumentDrafts::load($company, $this->credit);

    expect([$document->state, $document->totals['payable'] ?? null, $document->correction_reason])->toBe([Document::ISSUED, -65000, CreditNotes::REASON])
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        // Souhlas i vystavení ověří podpis nad touž zprávou souhlasu, ne nad obsahem akce.
        ->and(AcceptSignatures::$messages)->toBe(array_fill(0, 2, ProposalSignature::message($company->id, $proposal, $raised->payload_hash, ['decision' => 'approve'])));
});

it('text karty říká zbytek k úhradě i s platbami: po zaplacení 5 000 Kč zbude 9 480 Kč', function () {
    $company = $this->company;
    $paid = CompanyActions::run($company, new RecordManualPayment($this->invoice, 500000), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    $proposal = Proposals::approval($company, Proposals::room($company), CreditNotes::card($this->credit), text: null);

    expect($paid->ok())->toBeTrue()
        ->and(Proposals::load($company, $proposal)->payload['text'] ?? null)->toBe('Vystavit dobropis na -650 Kč k faktuře 2026000001? Důvod opravy: „Účtováno o hodinu víc.“ K úhradě pak zbude 9 480 Kč.');
});

it('souhlas bez podpisu nebo s neplatným podpisem dobropis nevystaví', function (?string $signature) {
    $proposal = Proposals::approval($this->company, Proposals::room($this->company), CreditNotes::card($this->credit), text: null);

    CreditNotes::approveCard($this->company, $proposal, $signature);

    expect(DocumentDrafts::load($this->company, $this->credit)->state)->toBe(Document::DRAFT);
})->with(['bez podpisu' => [null], 'neplatný podpis' => ['forged']]);

it('odmítnutý návrh dobropis nevystaví', function () {
    $company = $this->company;
    $proposal = Proposals::approval($company, Proposals::room($company), CreditNotes::card($this->credit), text: null);

    Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    expect(DocumentDrafts::load($company, $this->credit)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Declined);
});

it('když mezitím jiný dobropis opravil celou položku, starý souhlas nic nevystaví a návrh skončí failed', function () {
    $company = $this->company;
    $proposal = Proposals::approval($company, Proposals::room($company), CreditNotes::card($this->credit), text: null);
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

    $result = Proposals::raise($company, 'approval', ['command' => $command], Proposals::room($company));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'send' => true], 'invalid_payload'],
    'chybí důvod' => [fn (array $input) => array_diff_key($input, ['reason' => 1]), 'invalid_payload'],
    'částka textem' => [fn (array $input) => [...$input, 'payable' => '-650'], 'invalid_payload'],
    'opravy nejsou seznam' => [fn (array $input) => [...$input, 'corrections' => ['line' => 2, 'quantity' => '1']], 'invalid_payload'],
    'prázdné opravy' => [fn (array $input) => [...$input, 'corrections' => []], 'invalid_payload'],
    'oprava s polem navíc' => [fn (array $input) => [...$input, 'corrections' => [[...CreditNotes::quantity(2, '1'), 'price' => 1]]], 'invalid_payload'],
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
    $result = Proposals::raise($this->company, 'approval', ['text' => $text, 'command' => CreditNotes::card($this->credit)], Proposals::room($this->company));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe('invalid_payload');
})->with([
    'jiná částka' => ['Vystavit dobropis na -65 Kč k faktuře 2026000001? Důvod opravy: „Účtováno o hodinu víc.“ K úhradě pak zbude 14 480 Kč.'],
    'jiný důvod' => ['Vystavit dobropis na -650 Kč k faktuře 2026000001? Důvod opravy: „Sleva.“ K úhradě pak zbude 14 480 Kč.'],
]);

it('příkaz karty je v registru pod svým jménem a vždy žádá podpis', function () {
    expect(app(IssueCreditNoteCommand::class)->name())->toBe('issue_credit_note')
        ->and(app(IssueCreditNoteCommand::class)->requiresSignature())->toBeTrue();
});
