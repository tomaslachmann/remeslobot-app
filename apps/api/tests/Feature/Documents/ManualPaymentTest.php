<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Assistant\Subjects\Job\OpenJobDocuments;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\JobStatus;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;

/*
 * Platby ručně a stav úhrady (#52, tabulka testů schválená zakladatelem 5. 11. 2026). Částky v haléřích:
 * 2 375 Kč je 237 500.
 */

/** @return array{Company, User} */
function manualPaymentCompany(): array
{
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);

    return [$company, $owner];
}

/** Vystavená faktura na `$payable` haléřů se splatností 14 dní, u zakázky `$job` nebo u nové. */
function paymentIssued(Company $company, int $payable, ?string $job = null): string
{
    $id = DocumentDrafts::create($company, job: $job);
    CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: $payable));

    return $id;
}

function manualPay(Company $company, User $owner, string $documentId, ?int $amount = null, ?string $toldAt = null): Result
{
    return CompanyActions::run($company, new RecordManualPayment($documentId, $amount, $toldAt), actor: Actor::tradesman($company->id, $owner->id));
}

function paymentDocumentState(Company $company, string $documentId): BillingState
{
    return CompanyContext::run($company->id, fn () => DocumentBilling::state(DocumentDrafts::load($company, $documentId), $company->today()));
}

function paymentJobState(Company $company, string $jobId): BillingState
{
    return CompanyContext::run($company->id, fn () => DocumentBilling::ofJob($jobId, $company->today()));
}

it('„Novák zaplatil“: platba ručně s původem, kdo a kdy to řekl, a doklad je uhrazen', function () {
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);
    $toldAt = now()->setTime(9, 14)->subDay()->toAtomString();

    $result = manualPay($company, $owner, $id, toldAt: $toldAt);

    $payment = CompanyContext::run($company->id, fn () => DB::table('payments')->first());
    $allocation = CompanyContext::run($company->id, fn () => DB::table('payment_allocations')->first());
    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toMatchArray(['outstanding' => 0, 'billing_state' => 'paid'])
        ->and($payment)->toMatchObject(['source' => 'manual', 'amount' => 237500, 'currency' => 'CZK', 'told_by' => $owner->id, 'paid_on' => $company->timezone->localDate(now()->subDay())->__toString()])
        ->and(CarbonImmutable::parse($payment->told_at)->toAtomString())->toBe(CarbonImmutable::parse($toldAt)->toAtomString())
        ->and($allocation)->toMatchObject(['payment_id' => $payment->id, 'document_id' => $id, 'amount' => 237500])
        ->and(paymentDocumentState($company, $id))->toBe(BillingState::Paid)
        ->and(CompanyActions::events($company, 'payment.'))->toEqual([[
            'type' => 'payment.recorded',
            'aggregate_id' => $payment->id,
            'payload' => ['job_id' => DocumentDrafts::load($company, $id)->job_id, 'document_id' => $id, 'source' => 'manual'],
        ]]);
});

it('částečná platba 1 000 z 2 375: zbývá 1 375 a stav je k úhradě', function () {
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);

    $result = manualPay($company, $owner, $id, 100000);

    expect($result->data)->toMatchArray(['outstanding' => 137500, 'billing_state' => 'payable'])
        ->and(CompanyContext::run($company->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($company, $id))))->toBe(137500)
        ->and(paymentDocumentState($company, $id))->toBe(BillingState::Payable);

    expect(manualPay($company, $owner, $id)->data)->toMatchArray(['outstanding' => 0, 'billing_state' => 'paid']);
});

it('alokace, která by překročila částku dokladu, se odmítne a nic nevznikne', function (Closure $first, int $amount) {
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);
    $first($company, $owner, $id);

    $result = manualPay($company, $owner, $id, $amount);

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBeIn(['allocation_exceeds_document', 'nothing_to_pay'])
        ->and(CompanyActions::count($company, 'payment_allocations'))->toBe(CompanyActions::count($company, 'payments'))
        ->and(CompanyActions::count($company, 'payments'))->toBeLessThanOrEqual(1);
})->with([
    'o haléř víc než celý doklad' => [fn () => null, 237501],
    'zbytek po částečné platbě' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id, 100000), 137501],
    'uhrazený doklad' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id), 1],
]);

it('odmítne nekladnou částku, koncept, budoucí a neplatný čas původu', function (Closure $call, string $code) {
    [$company, $owner] = manualPaymentCompany();
    $issued = paymentIssued($company, 237500);

    $result = $call($company, $owner, $issued);

    expect($result->rejectionCode(''))->toBe($code)
        ->and(CompanyActions::count($company, 'payments'))->toBe(0);
})->with([
    'nula' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id, 0), 'invalid_payment_amount'],
    'záporná částka' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id, -100), 'invalid_payment_amount'],
    'koncept' => [fn (Company $c, User $o) => manualPay($c, $o, DocumentDrafts::create($c)), 'document_not_issued'],
    'čas v budoucnu' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id, toldAt: now()->addMinute()->toAtomString()), 'invalid_told_at'],
    'čas bez pásma' => [fn (Company $c, User $o, string $id) => manualPay($c, $o, $id, toldAt: '2026-11-23 09:14'), 'invalid_told_at'],
]);

it('platbu zapíše jen vlastník: člen, Bára sama za sebe ani systém ne', function (Closure $actorOf) {
    [$company, $owner] = manualPaymentCompany();
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    $id = paymentIssued($company, 237500);

    $result = CompanyActions::run($company, new RecordManualPayment($id), actor: $actorOf($company, $member));

    expect($result->rejectionCode(''))->toBe('money_owner_only')
        ->and(CompanyActions::count($company, 'payments'))->toBe(0)
        ->and(paymentDocumentState($company, $id))->toBe(BillingState::Payable);
})->with([
    'člen sám' => [fn (Company $c, User $member) => Actor::tradesman($c->id, $member->id)],
    'systém' => [fn (Company $c) => Actor::system($c->id)],
]);

it('třída rizika: Bára za vlastníka bez povolení oblasti platbu jen navrhne, s povolením zapíše a řekne, zákazník nikdy', function (Closure $actorOf, bool $granted, Verdict $verdict) {
    [$company, $owner] = manualPaymentCompany();
    $actor = $actorOf($company, $owner);

    $permissions = new class($granted) implements AreaPermissions
    {
        public function __construct(private bool $granted) {}

        public function granted(Actor $actor, string $type, ?string $personId): bool
        {
            return $this->granted;
        }
    };
    $decision = app()->make(RiskPolicy::class, ['permissions' => $permissions])->decide($actor, RecordManualPayment::class);

    expect($decision->verdict)->toBe($verdict);
})->with([
    'vlastník sám' => [fn (Company $c, User $o) => Actor::tradesman($c->id, $o->id), false, Verdict::Execute],
    'Bára za vlastníka bez povolení' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), false, Verdict::Propose],
    'Bára za vlastníka s povolením' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), true, Verdict::ExecuteAndNotify],
    'zákazník přes odkaz' => [fn (Company $c, User $o) => Actor::customerLink($c->id, $o->id), true, Verdict::Reject],
]);

it('zákazník přes odkaz platbu nezapíše ani s ID vlastníka', function () {
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);

    $result = CompanyActions::run($company, new RecordManualPayment($id), actor: Actor::customerLink($company->id, $owner->id));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and(CompanyActions::count($company, 'payments'))->toBe(0);
});

it('zaplacený doklad nemění stav zakázky: zakázka dál probíhá a stav úhrady je samostatně', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    Jobs::run($company, new OverrideJobStatus($job, JobStatus::InProgress, Jobs::load($company, $job)->version));
    // TODO(#502): zálohová faktura jako typ dokladu; dnes stejnou cestu ověří faktura.
    $id = paymentIssued($company, 237500, $job);

    manualPay($company, $owner, $id);

    expect(Jobs::load($company, $job)->status)->toBe(JobStatus::InProgress)
        ->and(paymentJobState($company, $job))->toBe(BillingState::Paid);
});

it('vícepráce po uhrazení vrátí stav úhrady zakázky na k úhradě', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    $first = paymentIssued($company, 237500, $job);
    manualPay($company, $owner, $first);
    expect(paymentJobState($company, $job))->toBe(BillingState::Paid);

    $extra = paymentIssued($company, 50000, $job);

    expect(paymentJobState($company, $job))->toBe(BillingState::Payable)
        ->and(paymentDocumentState($company, $first))->toBe(BillingState::Paid)
        ->and(paymentDocumentState($company, $extra))->toBe(BillingState::Payable);
});

it('stav úhrady: bez vystaveného dokladu nic, den splatnosti k úhradě, den po ní po splatnosti, uhrazený nikdy po splatnosti', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    $draft = DocumentDrafts::create($company, job: $job);
    expect(paymentJobState($company, $job))->toBe(BillingState::None)
        ->and(paymentDocumentState($company, $draft))->toBe(BillingState::None);

    $open = paymentIssued($company, 237500, $job);
    $paid = paymentIssued($company, 237500, $job);
    manualPay($company, $owner, $paid);
    $this->travel(14)->days();
    expect(paymentDocumentState($company, $open))->toBe(BillingState::Payable)
        ->and(paymentJobState($company, $job))->toBe(BillingState::Payable);

    $this->travel(1)->days();
    $fresh = paymentIssued($company, 50000, $job);
    expect(paymentDocumentState($company, $open))->toBe(BillingState::Overdue)
        ->and(paymentDocumentState($company, $paid))->toBe(BillingState::Paid)
        ->and(paymentDocumentState($company, $fresh))->toBe(BillingState::Payable)
        ->and(paymentJobState($company, $job))->toBe(BillingState::Overdue);
});

it('otevřený doklad zakázky pro myšlení: vystavený k úhradě nebo po splatnosti, ne koncept ani uhrazený', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    $open = fn () => CompanyContext::run($company->id, fn () => app(OpenJobDocuments::class)->existFor($job));
    DocumentDrafts::create($company, job: $job);
    expect($open())->toBeFalse();

    $id = paymentIssued($company, 237500, $job);
    expect($open())->toBeTrue();
    manualPay($company, $owner, $id, 100000);
    expect($open())->toBeTrue();
    $this->travel(15)->days();
    expect($open())->toBeTrue();

    manualPay($company, $owner, $id);
    expect($open())->toBeFalse();
});
