<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Doklad ve stopě vyřízené karty (#1508): den rozhovoru u karty, kterou vyřídil on sám, nese výsledek provedení
 * (`outcome`) a doklad, který schválení opravdu vystavilo (`document_id`); aplikace pod stopou nabídne jeho PDF. Exekutor
 * běží z logu událostí po commitu, proto Integration.
 *
 * | Situace | `outcome` | `document_id` |
 * |---|---|---|
 * | faktura schválená a provedená | approved | ID faktury, druh „Faktura“ a číslo |
 * | dobropis schválený a provedený | approved | ID dobropisu (ne faktury), druh „Dobropis“ a jeho číslo |
 * | schválení, které akce odmítla | failed | null (i druh a číslo) |
 * | jiná firma | stopu nevidí | – |
 * | týž člověk ve dvou firmách | den druhé firmy stopu první nenese | – |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Registry návrhů znovu a testovací ověření podpisu před prvním použitím akcí, jako `DocumentStoryTest`.
    Proposals::registerTestModules();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->user = $user;
    $this->userId = $user->id;
    $this->company = Companies::find($this->companyId);
    InvoiceMessages::realOutbound();
});

/** @return array<int, array<string, mixed>> stopa dnešních vyřízených karet čtená přes API a ověřená kontraktem */
function issuedTraces(mixed $test): array
{
    $day = $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/conversation/day")->assertOk();
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');

    return $day->json('decided_proposals');
}

/** Schválí kartu `$card` jeho podpisem a nechá exekutor příkaz provést. */
function approveSigned(mixed $test, string $card): void
{
    $hash = Proposals::load($test->company, $card)->payload_hash;
    expect(Proposals::answer($test->company, $test->userId, $card, ['decision' => 'approve'], new DeviceSignature($hash, Issuing::SIGNED))->ok())->toBeTrue();
    app(EventConsumers::class)->run();
}

/** Karta vystavení `$command` v místnosti zákazníka dokladu `$document`, schválená jím s podpisem a provedená exekutorem. */
function approvedIssue(mixed $test, string $document, array $command): string
{
    $card = Proposals::approval($test->company, CreditNotes::room($test->company, $document), $command, requiresSignature: true, text: null);
    approveSigned($test, $card);

    return $card;
}

/** Číslo vystaveného dokladu `$document`, jak je na dokladu. */
function issuedNumber(mixed $test, string $document): string
{
    return (string) CompanyContext::run($test->companyId, fn () => IssuedPayment::numberOf(Document::query()->findOrFail($document)));
}

it('schválená a provedená faktura: stopa nese approved, ID, druh a číslo vystavené faktury', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $card = approvedIssue($this, $draft, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)]);

    expect(issuedTraces($this))->toBe([['proposal_id' => $card, 'answer' => ['send_at' => 'now', 'decision' => 'approve'], 'answered_via' => 'card', 'outcome' => 'approved', 'document_id' => $draft, 'document_kind' => 'Faktura', 'document_number' => issuedNumber($this, $draft)]])
        ->and(issuedNumber($this, $draft))->not->toBe('');
});

it('dobropis: stopa nese ID dobropisu, ne faktury, ke které patří', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::draft($this->company, $invoice);
    $card = approvedIssue($this, $invoice, CreditNotes::card($credit));

    expect(issuedTraces($this)[0])->toMatchArray(['proposal_id' => $card, 'outcome' => 'approved', 'document_id' => $credit, 'document_kind' => 'Dobropis', 'document_number' => issuedNumber($this, $credit)]);
});

it('schválení, které akce odmítla (neprovedeno): stopa nese failed a žádný doklad', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $card = Proposals::approval($this->company, CreditNotes::room($this->company, $draft), ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)], requiresSignature: true, text: null);
    // Koncept se po založení karty změnil: vystavení podle karty odmítne, koncept zůstane konceptem.
    Issuing::draft($this->company, [Issuing::freeRow(150000)], $draft);
    approveSigned($this, $card);

    expect(issuedTraces($this)[0])->toMatchArray(['proposal_id' => $card, 'outcome' => 'failed', 'document_id' => null, 'document_kind' => null, 'document_number' => null]);
});

it('stopa každé firmy nese jen její vystavené doklady', function () {
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $mine = approvedIssue($this, $draft, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)]);
    $other = clone $this;
    ['token' => $other->token, 'company' => $other->companyId, 'user' => $otherUser] = CompanyDetailsApi::owner($this);
    $other->userId = $otherUser->id;
    $other->company = Companies::find($other->companyId);
    $otherDraft = Issuing::draft($other->company, [Issuing::freeRow()]);
    $theirs = approvedIssue($other, $otherDraft, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($other->company, $otherDraft)]);

    expect(array_map(fn (array $trace) => [$trace['proposal_id'], $trace['document_id']], issuedTraces($this)))->toBe([[$mine, $draft]])
        ->and(array_map(fn (array $trace) => [$trace['proposal_id'], $trace['document_id']], issuedTraces($other)))->toBe([[$theirs, $otherDraft]]);
    $this->withToken($other->token)->getJson("/api/companies/{$this->companyId}/conversation/day")->assertNotFound();
});

it('týž člověk ve dvou firmách: den druhé firmy nenese doklad vystavený v první', function () {
    ['company' => $secondId] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($secondId), $this->user);
    $draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $card = approvedIssue($this, $draft, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $draft)]);

    expect(array_column(issuedTraces($this), 'proposal_id'))->toBe([$card]);
    $second = $this->withToken($this->token)->getJson("/api/companies/{$secondId}/conversation/day")->assertOk();
    expect($second->json('decided_proposals'))->toBe([]);
});
