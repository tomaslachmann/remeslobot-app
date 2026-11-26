<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\IssueInvoice\InvoiceCardInput;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\Issuing;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Karta „Vystavit a poslat“ (#1160): koncept faktury se vystaví až po souhlasu řemeslníka s podpisem zařízení.
 * Exekutor návrhů je konzument logu, proto se skutečným commitem. Koncept: neplátce, 2 ks baterie po 1 400 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | koncept s řádky, založí se karta | schválení s `requires_signature`, text „Vystavit fakturu na 2 800 Kč (Jan Novák)?“, vstup nese položky, k úhradě, lhůtu, způsob platby a kanál `sms`; nic se nevystaví |
 * | souhlas s podpisem | faktura vystavená; podpis ověřen nad zprávou souhlasu; věta souhlasu s číslem, částkou a splatností, „Zákazníkovi zatím nic neodešlo.“ a upozornění na chybějící zápis v rejstříku |
 * | firma má zápis v rejstříku | věta souhlasu bez upozornění |
 * | koncept se mezitím změnil | nic se nevystaví, návrh failed, „Schváleno, ale nešlo to: mezitím se to změnilo.“ |
 * | chybí jméno zákazníka (fakturační údaje) | nic se nevystaví, Bára dostane důvod `RequiredDetails` ve větě souhlasu; koncept zůstane |
 * | firma mezitím nemá výchozí účet, bezhotovostní platba | nic se nevystaví, důvod `bank_account_required` ve větě souhlasu |
 * | řádek s odhadem sazby DPH (plátce) | karta vznikne s příznakem odhadu; souhlas nic nevystaví, důvod `document_incomplete` |
 * | řemeslník kartu odmítne | nic se nevystaví, koncept zůstane |
 * | souhlas bez podpisu | nic se nevystaví |
 * | neplatný vstup, cizí koncept, jiná verze, jiná částka, jiný náhled, vystavená faktura, koncept dobropisu, cizí zákazník, neznámý kanál | karta nevznikne s kódem |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    // Exekutor návrhů si ověřovač podpisů vezme při prvním použití, proto falešný hned na začátku.
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    AcceptSignatures::$messages = [];
    $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek');
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->input = fn (PaymentMethod $method = PaymentMethod::Cash): array => invoiceCardInput($this->company, $this->draft, $method);
    $this->card = fn (?array $input = null): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => $input ?? ($this->input)()], text: null);
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
});

/**
 * Vstup karty nad konceptem `$draft`, jak ho skládá založení karty, s výchozím kanálem zákazníka.
 *
 * @return array<string, mixed>
 */
function invoiceCardInput(Company $company, string $draft, PaymentMethod $method = PaymentMethod::Cash): array
{
    return CompanyContext::run($company->id, function () use ($draft, $method) {
        $document = Document::query()->findOrFail($draft);

        return InvoiceCardInput::of($document, $method, channel: InvoiceCardInput::defaultChannel($document));
    });
}

it('karta nese položky, k úhradě, lhůtu, způsob platby a kanál; do souhlasu nic nevystaví', function () {
    $proposal = ($this->card)();
    $raised = Proposals::load($this->company, $proposal);
    $input = $raised->payload['command']['input'];

    expect($raised->requires_signature)->toBeTrue()
        ->and($raised->payload['text'] ?? null)->toBe('Vystavit fakturu na 2 800 Kč (Jan Novák)?')
        ->and([$input['payable'], $input['payment_method'], $input['due_days'], $input['channel'], $input['preview']['buyer']])->toBe([280000, 'cash', PaymentTerms::DEFAULT_DUE_DAYS, 'sms', 'Jan Novák'])
        ->and($input['preview']['lines'])->toEqual([['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 140000, 'vat_code' => null, 'vat_rate_bp' => 0, 'vat_estimated' => false, 'total' => 280000]])
        ->and($input['preview_digest'])->toBe(Issuing::preview($this->company, $this->draft)->digest())
        ->and(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT);
});

it('souhlas s podpisem fakturu vystaví; věta souhlasu řekne číslo, částku, splatnost, že nic neodešlo, a chybějící zápis v rejstříku', function () {
    $company = $this->company;
    $proposal = ($this->card)();
    $raised = Proposals::load($company, $proposal);

    CreditNotes::approveCard($company, $proposal);
    $document = DocumentDrafts::load($company, $this->draft);

    expect([$document->state, $document->totals['payable'] ?? null, $document->payment_method, $document->due_date])->toBe([Document::ISSUED, 280000, 'cash', '2026-12-10'])
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince. Zákazníkovi zatím nic neodešlo. Na faktuře chybí údaj o zápisu v rejstříku; faktura platí i tak, ale řekni řemeslníkovi, ať ho doplní v údajích firmy.')
        // Souhlas i vystavení ověří podpis nad touž zprávou souhlasu, ne nad obsahem akce.
        ->and(AcceptSignatures::$messages)->toBe(array_fill(0, 2, ProposalSignature::message($company->id, $proposal, $raised->payload_hash, ['decision' => 'approve'])));
});

it('firma se zápisem v rejstříku: věta souhlasu bez upozornění', function () {
    CompanyActions::run($this->company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$this->company->id]));
    $proposal = ($this->card)();

    CreditNotes::approveCard($this->company, $proposal);

    expect(($this->spoken)($proposal))->toBe('Schváleno, je to hotové. Faktura 2026000001 (Jan Novák) je vystavená na 2 800 Kč se splatností 10. prosince. Zákazníkovi zatím nic neodešlo.');
});

it('koncept změněný mezi kartou a souhlasem: nic se nevystaví a starý souhlas skončí konfliktem verze', function () {
    $proposal = ($this->card)();
    Issuing::draft($this->company, [Issuing::freeRow(150000)], $this->draft);

    CreditNotes::approveCard($this->company, $proposal);

    expect(DocumentDrafts::load($this->company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: mezitím se to změnilo.');
});

it('neproveditelné vystavení po souhlasu: nic se nevystaví, Bára dostane důvod ve větě souhlasu a koncept zůstane', function (Closure $before, Closure $meanwhile, PaymentMethod $method, string $reason) {
    $company = $this->company;
    $before($company, $this->draft);
    $proposal = ($this->card)(invoiceCardInput($company, $this->draft, $method));
    $meanwhile($company, $this->draft);

    CreditNotes::approveCard($company, $proposal);

    expect(DocumentDrafts::load($company, $this->draft)->state)->toBe(Document::DRAFT)
        ->and(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->spoken)($proposal))->toBe("Schváleno, ale nešlo to: {$reason}");
})->with([
    'chybí jméno zákazníka' => [
        fn (Company $company) => Issuing::bankAccount($company),
        fn (Company $company, string $draft) => CompanyActions::run($company, new RunStatement('update persons set display_name = null, short_name = null where id = (select customer_person_id from jobs where id = ?)', [DocumentDrafts::load($company, $draft)->job_id])),
        PaymentMethod::Cashless,
        'Doklad nejde vystavit: zákazník zakázky nemá jméno.',
    ],
    'firma mezitím nemá výchozí účet' => [
        fn (Company $company) => Issuing::bankAccount($company),
        fn (Company $company) => CompanyActions::run($company, new RunStatement('update company_bank_accounts set is_default = false where company_id = ?', [$company->id])),
        PaymentMethod::Cashless,
        'Bezhotovostní doklad potřebuje bankovní účet firmy. Přidej účet, nebo vystav doklad v hotovosti.',
    ],
    'řádek s odhadem sazby DPH' => [
        function (Company $company, string $draft) {
            DraftRevisions::payer($company);
            Issuing::draft($company, [Issuing::freeRow(vatCode: 'standard', estimated: true)], $draft);
        },
        fn () => null,
        PaymentMethod::Cash,
        'Doklad nejde vystavit, dokud u každého řádku není jasná sazba DPH.',
    ],
]);

it('karta s odhadem sazby ukáže příznak odhadu u řádku', function () {
    DraftRevisions::payer($this->company);
    Issuing::draft($this->company, [Issuing::freeRow(vatCode: 'standard'), Issuing::freeRow(vatCode: 'standard', estimated: true)], $this->draft);

    $input = Proposals::load($this->company, ($this->card)())->payload['command']['input'];

    expect(array_column($input['preview']['lines'], 'vat_estimated'))->toBe([false, true]);
});

it('odmítnutá karta ani souhlas bez podpisu fakturu nevystaví', function (string $decision, ?string $signature) {
    $company = $this->company;
    $proposal = ($this->card)();

    if ($decision === 'approve') {
        CreditNotes::approveCard($company, $proposal, $signature);
    } else {
        Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'decline']);
        app(EventConsumers::class)->run();
    }

    expect(DocumentDrafts::load($company, $this->draft)->state)->toBe(Document::DRAFT);
})->with(['odmítnutí' => ['decline', null], 'bez podpisu' => ['approve', null], 'neplatný podpis' => ['approve', 'forged']]);

it('karta bez účtu firmy u bezhotovostní platby nevznikne a důvod říká proč', function () {
    expect(fn () => ($this->input)(PaymentMethod::Cashless))->toThrow(Rejection::class, 'Bezhotovostní doklad potřebuje bankovní účet firmy.');
});

it('neproveditelná karta nevznikne', function (Closure $input, string $code) {
    $company = $this->company;
    $other = Companies::create('Svoboda');
    $foreign = Issuing::draft($other, [Issuing::freeRow()]);

    $result = Proposals::raise($company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => $input(($this->input)(), $company, $this->draft, $foreign)]], $this->room);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(CompanyContext::run($company->id, fn () => Proposal::query()->count()))->toBe(0);
})->with([
    'pole navíc' => [fn (array $input) => [...$input, 'send' => true], 'invalid_payload'],
    'chybí kanál' => [fn (array $input) => array_diff_key($input, ['channel' => 1]), 'invalid_payload'],
    'neznámý kanál' => [fn (array $input) => [...$input, 'channel' => 'pigeon'], 'invalid_payload'],
    'neznámý způsob platby' => [fn (array $input) => [...$input, 'payment_method' => 'barter'], 'invalid_payload'],
    'částka textem' => [fn (array $input) => [...$input, 'payable' => '2800'], 'total_changed'],
    'koncept cizí firmy' => [fn (array $input, Company $company, string $draft, string $foreign) => [...$input, 'document_id' => $foreign], 'invalid_payload'],
    'jiná verze konceptu' => [fn (array $input) => [...$input, 'expected_version' => 1], 'stale_version'],
    'jiná částka' => [fn (array $input) => [...$input, 'payable' => 250000], 'total_changed'],
    'jiný otisk' => [fn (array $input) => [...$input, 'preview_digest' => str_repeat('0', 64)], 'preview_changed'],
    'jiný náhled' => [fn (array $input) => [...$input, 'preview' => [...$input['preview'], 'buyer' => 'Karel Svoboda']], 'preview_changed'],
    'lhůta mimo mez' => [fn (array $input) => [...$input, 'due_days' => 400], 'invalid_due_term'],
    'koncept dobropisu' => [fn (array $input, Company $company) => [...$input, 'document_id' => CreditNotes::draft($company, CreditNotes::invoice($company))], 'invalid_payload'],
]);

it('vystavenou fakturu karta znovu nenabídne', function () {
    CreditNotes::approveCard($this->company, ($this->card)());

    $result = Proposals::raise($this->company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => [...($this->input)(), 'expected_version' => DocumentDrafts::load($this->company, $this->draft)->version]]], $this->room);

    expect($result->data['code'] ?? null)->toBe('document_already_issued');
});

it('karta v místnosti jiného zákazníka, než je zákazník zakázky, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['command' => ['type' => IssueInvoiceCommand::NAME, 'input' => ($this->input)()]], Proposals::room($this->company));

    expect($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('karta s textem, který neodpovídá vstupu, nevznikne', function () {
    $result = Proposals::raise($this->company, 'approval', ['text' => 'Vystavit fakturu na 28 Kč (Jan Novák)?', 'command' => ['type' => IssueInvoiceCommand::NAME, 'input' => ($this->input)()]], $this->room);

    expect($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('příkaz karty je v registru pod svým jménem a vždy žádá podpis', function () {
    expect(app(IssueInvoiceCommand::class)->name())->toBe('issue_invoice')
        ->and(app(IssueInvoiceCommand::class)->requiresSignature())->toBeTrue();
});
