<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Proposals;

/*
 * Věta řemeslníka „Novák zaplatil“ jako platba (#52 část B) přes šev tahu s fake modelem: Bára zavolá
 * `record_payment` a bez povolení oblasti peníze z volání vznikne karta s příkazem `record_payment`. Po souhlasu
 * zapíše platbu `RecordManualPayment` za řemeslníka s časem jeho zprávy. Přeplatek a zakázka bez dokladu kartu
 * nezaloží a Bára dostane radu (zakladatel 23. 11. 2026). Že model pozná, kdo a kolik zaplatil, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Vystavená faktura na `$payable` haléřů u zakázky scény. */
function sceneInvoice(Appointments $scene, int $payable): string
{
    $id = DocumentDrafts::create($scene->company, job: $scene->jobId);
    CompanyActions::run($scene->company, new IssueDocumentContent($id, lumpSum: $payable));

    return $id;
}

/** Řemeslník napíše `$said` a Bára zavolá `record_payment` s každým vstupem z `$inputs`. */
function paymentCall(Appointments $scene, string $said, array ...$inputs): FakeModel
{
    $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(RecordPaymentTool::NAME, ['document_number' => null, 'amount' => null, 'job_id' => $scene->jobId, ...$input], id: "call_pay_{$i}"), $inputs, array_keys($inputs));
    $model = TradesmanTurns::ask($scene, $said, [...$calls, Reply::withText('Máš to na kartě.')]);
    Turns::drainEvents();

    return $model;
}

/** @return list<array{id: string, status: string, payload: array<string, mixed>}> */
function paymentCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RecordPaymentCommand::NAME])->orderBy('created_at')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
}

function paymentResult(FakeModel $model, int $index = 0): array
{
    [$text, $error] = ReplyTurns::results($model)[$index];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

function approvePayment(Appointments $scene, string $cardId): void
{
    Proposals::answer($scene->company, $scene->workerId, $cardId, ['decision' => 'approve']);
    Turns::drainEvents();
}

function scenePayments(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('payments')->get()->all());
}

function sceneDocumentState(Appointments $scene, string $documentId): BillingState
{
    return CompanyContext::run($scene->company->id, fn () => DocumentBilling::state(DocumentDrafts::load($scene->company, $documentId), $scene->company->today()));
}

function lastSaidAt(Appointments $scene): string
{
    return CompanyContext::run($scene->company->id, fn () => CarbonImmutable::parse(DB::table('conversation_entries')->where('kind', 'text_user')->orderByDesc('seq')->value('created_at'))->utc()->toAtomString());
}

it('„Novák zaplatil“: z volání je karta, bez souhlasu se nic nezapíše; po souhlasu platba s časem zprávy a doklad je uhrazený', function () {
    $document = sceneInvoice($this->scene, 237500);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);

    $model = paymentCall($this->scene, 'Novák zaplatil.', []);
    [$card] = paymentCards($this->scene);

    expect(paymentResult($model))->toBe([ProposeDecision::PENDING, false])
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['text'])->toStartWith('Zapsat platbu 2 375 Kč od ')
        ->and($card['payload']['text'])->toEndWith("k dokladu {$number}? Doklad tím bude uhrazený.")
        ->and($card['payload']['command']['input'])->toMatchArray(['document_id' => $document, 'amount' => null, 'told_at' => lastSaidAt($this->scene)])
        ->and(scenePayments($this->scene))->toBe([]);

    approvePayment($this->scene, $card['id']);

    [$payment] = scenePayments($this->scene);
    expect($payment->told_by)->toBe($this->scene->workerId)
        ->and(CarbonImmutable::parse($payment->told_at)->utc()->toAtomString())->toBe(lastSaidAt($this->scene))
        ->and(sceneDocumentState($this->scene, $document))->toBe(BillingState::Paid);
});

it('částečná platba zavolaná dvakrát z téže zprávy dá jednu kartu a jednu platbu, zbývá 1 375 Kč', function () {
    $document = sceneInvoice($this->scene, 237500);

    $model = paymentCall($this->scene, 'Novák mi dal tisícovku.', ['amount' => 100000], ['amount' => 100000]);
    $cards = paymentCards($this->scene);

    expect($cards)->toHaveCount(1)
        ->and(paymentResult($model, 1))->toBe([ProposeDecision::PENDING, false])
        ->and($cards[0]['payload']['text'])->toEndWith('Zbude zaplatit 1 375 Kč.');

    approvePayment($this->scene, $cards[0]['id']);

    expect(scenePayments($this->scene))->toHaveCount(1)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($this->scene->company, $document))))->toBe(137500)
        ->and(sceneDocumentState($this->scene, $document))->toBe(BillingState::Payable);
});

it('přeplatek kartu nezaloží: Bára dostane zbytek dokladu a radu zeptat se zpět', function () {
    sceneInvoice($this->scene, 237500);

    $model = paymentCall($this->scene, 'Novák dal 2 500.', ['amount' => 250000]);

    expect(paymentResult($model))->toBe([sprintf(PaymentTarget::OVERPAID, '2 375 Kč'), true])
        ->and(paymentCards($this->scene))->toBe([])
        ->and(scenePayments($this->scene))->toBe([]);
});

it('zakázka bez vystaveného dokladu: platba se odmítne s radou nabídnout fakturu', function () {
    DocumentDrafts::create($this->scene->company, job: $this->scene->jobId);

    $model = paymentCall($this->scene, 'Novák zaplatil zálohu.', []);

    expect(paymentResult($model))->toBe([PaymentTarget::NO_DOCUMENT, true])
        ->and(paymentCards($this->scene))->toBe([]);
});

it('víc dokladů k úhradě: bez čísla se Bára zeptá, s číslem vznikne karta k tomu dokladu', function () {
    $first = sceneInvoice($this->scene, 237500);
    $second = sceneInvoice($this->scene, 50000);
    $numbers = CompanyContext::run($this->scene->company->id, fn () => array_map(fn (string $id) => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $id))->documentNumber, [$first, $second]));

    $model = paymentCall($this->scene, 'Novák zaplatil.', [], ['document_number' => $numbers[1]]);

    expect(paymentResult($model))->toBe([sprintf(PaymentTarget::WHICH, "{$numbers[0]} (zbývá 2 375 Kč), {$numbers[1]} (zbývá 500 Kč)"), true])
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['document_id'], paymentCards($this->scene)))->toBe([$second]);
});

it('nástroj má jen řemeslník, zákazník ani telefon ho nedostanou', function () {
    expect(app(RecordPaymentTool::class)->modes())->toBe([AssistantMode::Tradesman]);
});
