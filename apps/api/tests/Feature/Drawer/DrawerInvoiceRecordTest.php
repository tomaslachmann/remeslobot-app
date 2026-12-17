<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\PriceList;
use Tests\Support\Users\SignIns;

/*
 * Hlavička faktury pro aplikaci (#2066, díl a z dělení #292): `GET /drawer/records/invoices/{id}` čte stejný druh
 * záznamu jako Bára, jen s částkami v haléřích. Faktury jsou vystavené 2. 11. 2026 se splatností za 14 dní.
 */

beforeEach(function () {
    $this->travelTo('2026-11-02 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->job = DocumentDrafts::job($this->firm);
    $this->issue = function (int $payable, ?int $paid = null, ?string $job = null) {
        $id = DocumentDrafts::create($this->firm, job: $job ?? $this->job);
        expect(CompanyActions::run($this->firm, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();
        if ($paid !== null) {
            expect(CompanyActions::run($this->firm, new RecordManualPayment($id, $paid), actor: Actor::tradesman($this->company, $this->user->id))->ok())->toBeTrue();
        }

        return $id;
    };
    $this->show = fn (string $id, ?string $token = null, ?string $company = null) => $this->withToken($token ?? $this->token)
        ->getJson('/api/companies/'.($company ?? $this->company).'/drawer/records/invoices/'.$id);
});

it('hlavička nese číslo, odběratele, dny, částky v haléřích a stav úhrady; neplátce je vat_payer false', function () {
    $id = ($this->issue)(237500, 100000);

    $read = ($this->show)($id)->assertOk();

    expect($read->json())->toMatchArray([
        'address' => "invoices/{$id}",
        'number' => '2026000001',
        'buyer' => 'Jan Novák',
        'issue_date' => '2026-11-02',
        'due_date' => '2026-11-16',
        'payable_hellers' => 237500,
        'outstanding_hellers' => 137500,
        'currency' => 'CZK',
        'vat_payer' => false,
        'billing_state' => 'payable',
        'job' => "jobs/{$this->job}",
    ])->and($read->json('customer'))->toStartWith('people/');
    ApiContract::matches($read, 'GET', '/companies/{company}/drawer/records/invoices/{invoice}');
});

it('plátce DPH má ve snímku dokladu vat_payer true', function () {
    PriceList::vatPayer($this->firm, true);

    expect(($this->show)(($this->issue)(120000))->assertOk()->json('vat_payer'))->toBeTrue();
});

it('uhrazená je paid se zbytkem nula, po splatnosti overdue', function () {
    $paid = ($this->issue)(480000, 480000);
    $late = ($this->issue)(120000);
    $this->travelTo('2026-11-20 09:00:00');

    expect(($this->show)($paid)->assertOk()->json())->toMatchArray(['billing_state' => 'paid', 'outstanding_hellers' => 0, 'payable_hellers' => 480000])
        ->and(($this->show)($late)->assertOk()->json())->toMatchArray(['billing_state' => 'overdue', 'outstanding_hellers' => 120000]);
});

it('přeplatek: zaplacená faktura opravená dobropisem má zbytek záporný a stav paid, nic se nevynuluje', function () {
    $id = ($this->issue)(120000, 120000);
    $credit = CreditNotes::issue($this->firm, $id, [CreditNotes::amount(1, 10000)], -10000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    expect(($this->show)($id)->assertOk()->json())->toMatchArray(['billing_state' => 'paid', 'payable_hellers' => 120000, 'outstanding_hellers' => -10000]);
});

it('doklad, který neexistuje, koncept nebo dobropis jsou 404 bez ModelNotFoundException v těle', function () {
    $draft = DocumentDrafts::create($this->firm, job: $this->job);
    $credit = CreditNotes::issue($this->firm, ($this->issue)(120000), [CreditNotes::amount(1, 10000)], -10000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    foreach ([(string) Str::uuid7(), $draft, (string) $credit->data['document_id']] as $id) {
        $response = ($this->show)($id)->assertNotFound();
        expect($response->json('message'))->not->toContain('No query results');
    }
});

it('fakturu z firmy B firma A nepřečte: čtení přes ID firmy B je 404', function () {
    ['token' => $foreignToken, 'company' => $foreign] = CompanyDetailsApi::owner($this);
    $foreignFirm = Companies::find($foreign);
    $theirs = DocumentDrafts::create($foreignFirm);
    expect(CompanyActions::run($foreignFirm, new IssueDocumentContent($theirs, lumpSum: 100000))->ok())->toBeTrue();

    ($this->show)($theirs)->assertNotFound();
    ($this->show)($theirs, company: $foreign)->assertNotFound();
    ($this->show)($theirs, $foreignToken, $foreign)->assertOk();
});

it('finance vidí jen vlastník: člen dostane odmítnutí records_owner_only, ne 500', function () {
    $id = ($this->issue)(120000);
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    expect(($this->show)($id, $memberToken)->assertUnprocessable()->json('code'))->toBe('records_owner_only');
});
