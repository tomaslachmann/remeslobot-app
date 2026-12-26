<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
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
use Tests\Support\Assistant\PhoneTestMode;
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

/**
 * Vystavená faktura `CreditNotes::INVOICE` v `get_job_details` i s obsahem (#635): částky ve tvaru k vyslovení, bez účtu a VS.
 *
 * @return array<string, mixed>
 */
function jobDetailsInvoice(string $id, string $state, string $outstanding): array
{
    return [
        'id' => $id,
        'doc_type' => 'invoice',
        'number' => '2026000001',
        'state' => $state,
        'totals' => ['base' => '15 130 Kč', 'vat' => '0 Kč', 'total' => '15 130 Kč'],
        'payable' => '15 130 Kč',
        'outstanding' => $outstanding,
        'due_date' => '2026-11-19',
        'lines' => [
            ['name' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '9 930 Kč'],
            ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '5 200 Kč'],
        ],
    ];
}

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));

    $this->readDetails = function (Appointments $scene, string $jobId, AssistantMode $mode = AssistantMode::Customer): ToolOutcome {
        $room = (string) Rooms::sms($scene->company, '777123456', 'Jak to vypadá se zakázkou?')->roomId;
        FakeModel::swap([
            Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $jobId], id: 'call_details'),
            Reply::withText('Podívám se.'),
            ReplyTurns::forcedFails(),
        ]);
        Turns::run($scene->company, $room, $mode);

        return RecordingDecision::output('call_details');
    };
});

it('v hovoru má termín zakázky i splatnost faktury vedle strojového údaje i mluvenou podobu', function () {
    $scene = Appointments::scene();
    $invoice = DocumentDrafts::create($scene->company, job: $scene->jobId);
    GoldenDocuments::billedBuyer($scene->company, $invoice);
    GoldenDocuments::issue($scene->company, $invoice, CreditNotes::INVOICE);
    $scene->agreed(Appointments::slot('2026-11-19 14:00'));
    PhoneTestMode::register();

    $result = ($this->readDetails)($scene, $scene->jobId, AssistantMode::Phone);
    $body = json_decode($result->text, true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($body['appointments'][0]['parts'][0])->toMatchArray([
        'starts_at' => '2026-11-19T14:00:00+01:00',
        'spoken' => 've čtvrtek devatenáctého listopadu ve čtrnáct hodin',
    ])->and($body['documents'][0])->toMatchArray(['due_date' => '2026-11-19', 'spoken_due_date' => 've čtvrtek devatenáctého listopadu']);
});

it('vrátí odeslanou nabídku a vystavenou fakturu se stavem, číslem a obsahem, bez účtu (#635)', function () {
    $scene = Appointments::scene();
    $company = $scene->company;
    $quote = CompanyActions::run($company, new CreateQuote($scene->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new EditQuote($quote, 2, Quotes::content('Nový koncept')))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new CreateQuote($scene->jobId, Quotes::content()))->ok())->toBeTrue();

    $invoice = DocumentDrafts::create($company, job: $scene->jobId);
    DocumentDrafts::create($company, job: $scene->jobId);
    GoldenDocuments::billedBuyer($company, $invoice);
    GoldenDocuments::issue($company, $invoice, CreditNotes::INVOICE);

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
                'status' => 'quoted',
                'has_address' => false,
                'appointments' => [],
                'quotes' => [['id' => $quote, 'number' => 1, 'state' => 'sent']],
                'documents' => [jobDetailsInvoice($invoice, 'payable', '15 130 Kč')],
            ],
        ])
        ->and($outcome->text)->not->toContain('1513000')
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

it('dobropis nemá vlastní úhradu ani zbytek a faktura po stornu platby je znovu po splatnosti se zbytkem po dobropisu', function () {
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
            jobDetailsInvoice($invoice, 'overdue', '14 480 Kč'),
            // Dobropis vlastní úhradu nemá: zbytek chybí, jeho nula by se četla jako „zaplaceno“.
            ['id' => $creditId, 'doc_type' => 'credit_note', 'number' => 'D2026000001', 'state' => 'none', 'totals' => ['base' => '-650 Kč', 'vat' => '0 Kč', 'total' => '-650 Kč'], 'payable' => '-650 Kč', 'due_date' => '2026-11-23', 'lines' => [
                ['name' => 'Práce', 'quantity' => '-1.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '-650 Kč'],
            ]],
        ]);
});

it('částka faktury z get_job_details napsaná volným textem bez tvrzení: kontrola pro ni nemá oporu a k zákazníkovi neodejde (#635)', function () {
    $scene = Appointments::scene();
    $invoice = DocumentDrafts::create($scene->company, job: $scene->jobId);
    GoldenDocuments::billedBuyer($scene->company, $invoice);
    GoldenDocuments::issue($scene->company, $invoice, CreditNotes::INVOICE);
    $room = (string) Rooms::sms($scene->company, '777123456', 'Kolik mám zaplatit za fakturu?')->roomId;
    $model = FakeModel::swap([
        Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $scene->jobId], id: 'call_details'),
        ReplyTurns::call('Faktura je na 15 130 Kč se splatností 19. listopadu.'), ReplyTurns::checkFinds('15 130 Kč'),
        ReplyTurns::call('Faktura je na 15 130 Kč.', [], 'call_second'), ReplyTurns::checkFinds('15 130 Kč'),
    ]);

    Turns::run($scene->company, $room);
    $checks = ReplyTurns::checkCalls($model);

    // Bára částku z nástroje viděla, kontrola ji nikde mimo text odpovědi nedostane: výsledek čtecího nástroje oporu nedává.
    expect(RecordingDecision::output('call_details')->text)->toContain('15 130 Kč')
        ->and($checks)->toHaveCount(2);
    foreach ($checks as $check) {
        $input = ReplyTurns::checkInput($check);
        unset($input['reply']);
        expect($input['claims'])->toBe([])
            ->and(json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('15 130')->not->toContain('2026-11-19');
    }
    // Že nic neodejde, dává tu nález ze skriptu fake kontroly; živě to ověřuje orchestrátor.
    expect(implode("\n", array_column(Turns::outbound($scene->company, $room), 'body')))->not->toContain('15 130');
});
