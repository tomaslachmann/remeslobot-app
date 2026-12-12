<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    $this->readDetails = function (Appointments $scene, string $jobId): ToolOutcome {
        $room = (string) Rooms::sms($scene->company, '777123456', 'Jak to vypadá se zakázkou?')->roomId;
        FakeModel::swap([
            Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $jobId], id: 'call_details'),
            Reply::withText('Podívám se.'),
            ReplyTurns::forcedFails(),
        ]);
        Turns::run($scene->company, $room);

        return RecordingDecision::output('call_details');
    };
});

it('vrátí odeslanou nabídku a vystavenou fakturu se stavem, číslem a bez platebních údajů', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $quote = CompanyActions::run($company, new CreateQuote($scene->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new EditQuote($quote, 2, Quotes::content('Nový koncept')))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new CreateQuote($scene->jobId, Quotes::content()))->ok())->toBeTrue();

    $invoice = DocumentDrafts::create($company, job: $scene->jobId);
    DocumentDrafts::create($company, job: $scene->jobId);
    GoldenDocuments::billedBuyer($company, $invoice);
    $issued = GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);

    $otherJob = Jobs::create($company, $scene->customerId, 'Vedlejší zakázka');
    $otherQuote = CompanyActions::run($company, new CreateQuote($otherJob, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($otherQuote, 1))->ok())->toBeTrue();
    DocumentDrafts::issue($company, DocumentDrafts::create($company, job: $otherJob));

    $outcome = ($this->readDetails)($scene, $scene->jobId);

    expect($outcome->isError)->toBeFalse()
        ->and(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR))->toBe([
            'source' => JobDetailsTool::NAME,
            'body' => [
                'id' => $scene->jobId,
                'title' => 'Koupelna Nováková',
                'status' => 'enquiry',
                'has_address' => false,
                'appointments' => [],
                'quotes' => [['id' => $quote, 'number' => 1, 'state' => 'sent']],
                'documents' => [['id' => $invoice, 'doc_type' => 'invoice', 'number' => '2026000001', 'state' => 'payable']],
            ],
        ])
        ->and($outcome->text)->not->toContain('1513000')
        ->and($outcome->text)->not->toContain((string) $issued->due_date)
        ->and($outcome->text)->not->toContain(GoldenDocuments::ACCOUNT['number']);
});

it('nevrátí odeslanou nabídku ani vystavený doklad z cizí zakázky', function (bool $sameCompany) {
    $scene = Appointments::scene();
    $other = $sameCompany ? $scene->otherCustomer() : Appointments::scene();
    $quote = CompanyActions::run($other->company, new CreateQuote($other->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($other->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $invoice = DocumentDrafts::create($other->company, job: $other->jobId);
    GoldenDocuments::billedBuyer($other->company, $invoice);
    DocumentDrafts::issue($other->company, $invoice);

    BlindFake::knows($other->jobId, 'schválně cizí zakázka (jiný zákazník nebo firma): test hlídá, že z ní nic nevrátí');
    $own = ($this->readDetails)($scene, $scene->jobId);
    $foreign = ($this->readDetails)($scene, $other->jobId);

    expect($own->isError)->toBeFalse()
        ->and(json_decode($own->text, true, flags: JSON_THROW_ON_ERROR)['body'])->toMatchArray(['quotes' => [], 'documents' => []])
        ->and($foreign->isError)->toBeTrue()
        ->and($foreign->text)->toContain($sameCompany ? CustomerScopeStep::OTHER_CUSTOMER : JobDetailsTool::NOT_FOUND)
        ->and($foreign->text)->not->toContain($quote)
        ->and($foreign->text)->not->toContain($invoice);
})->with(['jiný zákazník' => [true], 'jiná firma' => [false]]);

it('poslední den platnosti je nabídka odeslaná a další den má stav lapsed', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $quote = CompanyActions::run($company, new CreateQuote($scene->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    $this->travelTo(Appointments::at('2026-12-05 10:00'));
    $valid = ($this->readDetails)($scene, $scene->jobId);
    expect($valid->isError)->toBeFalse()
        ->and(json_decode($valid->text, true, flags: JSON_THROW_ON_ERROR)['body']['quotes'])->toBe([
            ['id' => $quote, 'number' => 1, 'state' => 'sent'],
        ]);

    $this->travelTo(Appointments::at('2026-12-06 10:00'));
    $lapsed = ($this->readDetails)($scene, $scene->jobId);
    expect($lapsed->isError)->toBeFalse()
        ->and(json_decode($lapsed->text, true, flags: JSON_THROW_ON_ERROR)['body']['quotes'])->toBe([
            ['id' => $quote, 'number' => 1, 'state' => 'lapsed'],
        ]);
});

it('dobropis nemá vlastní úhradu a faktura po stornu platby je znovu po splatnosti', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $invoice = DocumentDrafts::create($company, job: $scene->jobId);
    GoldenDocuments::billedBuyer($company, $invoice);
    GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);
    $credit = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -65000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $creditId = $credit->data['document_id'];

    $payment = CompanyActions::run($company, new RecordManualPayment($invoice), actor: $scene->tradesman());
    expect($payment->ok())->toBeTrue((string) $payment->reason);
    $paid = ($this->readDetails)($scene, $scene->jobId);
    expect($paid->isError)->toBeFalse()
        ->and(json_decode($paid->text, true, flags: JSON_THROW_ON_ERROR)['body']['documents'][0]['state'])->toBe('paid');

    $this->travelTo(Appointments::at('2026-11-25 10:00'));
    $reversal = CompanyActions::run($company, new ReversePayment($payment->data['payment_id']), actor: $scene->tradesman());
    expect($reversal->ok())->toBeTrue((string) $reversal->reason);

    $outcome = ($this->readDetails)($scene, $scene->jobId);
    expect($outcome->isError)->toBeFalse()
        ->and(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body']['documents'])->toBe([
            ['id' => $invoice, 'doc_type' => 'invoice', 'number' => '2026000001', 'state' => 'overdue'],
            ['id' => $creditId, 'doc_type' => 'credit_note', 'number' => 'D2026000001', 'state' => 'none'],
        ]);
});
