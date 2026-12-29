<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Effect;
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
        ->and($payment)->toMatchObject(['source' => 'manual', 'amount' => 237500, 'currency' => 'CZK', 'told_by' => $owner->id, 'paid_on' => $company->timezone->localDate(CarbonImmutable::parse($toldAt))->__toString()])
        ->and(CarbonImmutable::parse($payment->told_at)->toAtomString())->toBe(CarbonImmutable::parse($toldAt)->toAtomString())
        ->and($allocation)->toMatchObject(['payment_id' => $payment->id, 'document_id' => $id, 'amount' => 237500])
        ->and(paymentDocumentState($company, $id))->toBe(BillingState::Paid)
        ->and(CompanyActions::events($company, 'payment.'))->toEqual([[
            'type' => 'payment.recorded',
            'aggregate_id' => $payment->id,
            'payload' => ['job_id' => DocumentDrafts::load($company, $id)->job_id, 'person_id' => null, 'document_id' => $id, 'source' => 'manual'],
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

it('třída rizika: Bára za vlastníka bez povolení oblasti platbu jen navrhne, s povolením zapíše a řekne (storno existuje), zákazník nikdy', function (Closure $actorOf, bool $granted, Verdict $verdict) {
    [$company, $owner] = manualPaymentCompany();
    $actor = $actorOf($company, $owner);

    $permissions = new class($granted) implements AreaPermissions
    {
        public function __construct(private bool $granted) {}

        public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
        {
            return $this->granted;
        }
    };
    $decision = app()->make(RiskPolicy::class, ['permissions' => $permissions])->decideFor($actor, RecordManualPayment::class, []);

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

it('stav úhrady víc zakázek naráz: každá podle všech svých dokladů, stejně jako jedna zakázka (review #1421 kolo 2 L1)', function () {
    [$company, $owner] = manualPaymentCompany();
    $overdue = DocumentDrafts::job($company);
    paymentIssued($company, 237500, $overdue);
    $this->travel(15)->days();
    $mixed = DocumentDrafts::job($company);
    paymentIssued($company, 237500, $mixed);
    manualPay($company, $owner, paymentIssued($company, 50000, $mixed));
    $paid = DocumentDrafts::job($company);
    manualPay($company, $owner, paymentIssued($company, 50000, $paid));
    $draftOnly = DocumentDrafts::job($company);
    DocumentDrafts::create($company, job: $draftOnly);
    $jobs = [$mixed, $draftOnly, $overdue, $paid];

    $states = CompanyContext::run($company->id, fn () => DocumentBilling::ofJobs($jobs, $company->today()));

    expect($states)->toBe([$mixed => BillingState::Payable, $draftOnly => BillingState::None, $overdue => BillingState::Overdue, $paid => BillingState::Paid])
        ->and(array_map(fn (string $job) => paymentJobState($company, $job), $jobs))->toBe(array_values($states));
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

it('čas původu s pásmem se uloží jako okamžik: „řekl jsi 9:14“ je 9:14 v pásmu firmy v zimě i v létě', function (string $now, string $toldAt, string $utc) {
    $this->travelTo(CarbonImmutable::parse($now));
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);

    expect(manualPay($company, $owner, $id, toldAt: $toldAt)->outcome)->toBe(Outcome::Ok);

    $stored = CompanyContext::run($company->id, fn () => DB::selectOne(
        "select to_char(told_at at time zone 'UTC', 'YYYY-MM-DD HH24:MI') as utc, to_char(told_at at time zone 'Europe/Prague', 'HH24:MI') as local from payments",
    ));
    expect($stored->utc)->toBe($utc)->and($stored->local)->toBe('09:14');
})->with([
    'zima, +01:00' => ['2026-11-23T12:00:00Z', '2026-11-23T09:14:00+01:00', '2026-11-23 08:14'],
    'léto, +02:00' => ['2026-07-15T12:00:00Z', '2026-07-15T09:14:00+02:00', '2026-07-15 07:14'],
]);

it('budoucnost času původu se posuzuje jako okamžik, ne jako místní čas', function (string $toldAt, bool $accepted) {
    $this->travelTo(CarbonImmutable::parse('2026-11-23T12:00:00Z'));
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);

    $result = manualPay($company, $owner, $id, toldAt: $toldAt);

    expect($result->ok())->toBe($accepted)
        ->and($result->ok() ? null : $result->rejectionCode(''))->toBe($accepted ? null : 'invalid_told_at');
})->with([
    '12:30 v Praze je 11:30 UTC, minulost' => ['2026-11-23T12:30:00+01:00', true],
    '13:30 v Praze je 12:30 UTC, budoucnost' => ['2026-11-23T13:30:00+01:00', false],
]);

it('den platby je den v pásmu firmy, i těsně po půlnoci', function (string $toldAt, string $paidOn) {
    $this->travelTo(CarbonImmutable::parse('2026-11-23T12:00:00Z'));
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);

    manualPay($company, $owner, $id, toldAt: $toldAt);

    expect(CompanyContext::run($company->id, fn () => DB::table('payments')->value('paid_on')))->toBe($paidOn);
})->with([
    '23:30 UTC je 0:30 v Praze' => ['2026-11-22T23:30:00+00:00', '2026-11-23'],
    '22:30 UTC je 23:30 v Praze' => ['2026-11-22T22:30:00+00:00', '2026-11-22'],
]);

it('po splatnosti se počítá podle dne firmy: o půlnoci v Praze, ne v UTC', function (string $at, string $state) {
    $this->travelTo(CarbonImmutable::parse('2026-11-09T12:00:00Z'));
    [$company, $owner] = manualPaymentCompany();
    $id = paymentIssued($company, 237500);
    expect(DocumentDrafts::load($company, $id)->due_date)->toBe('2026-11-23');
    $this->travelTo(CarbonImmutable::parse($at));

    expect(manualPay($company, $owner, $id, 100000)->data['billing_state'] ?? null)->toBe($state);
})->with([
    'den splatnosti 23:30 v Praze' => ['2026-11-23T22:30:00Z', 'payable'],
    'den po splatnosti 0:30 v Praze' => ['2026-11-23T23:30:00Z', 'overdue'],
]);

it('stavy sady dokladů jedním dotazem: každý doklad má své alokace, zakázka je uhrazená, až když jsou všechny', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    $open = paymentIssued($company, 237500, $job);
    $paid = paymentIssued($company, 50000, $job);
    manualPay($company, $owner, $paid);

    $states = CompanyContext::run($company->id, fn () => DocumentBilling::states([DocumentDrafts::load($company, $open), DocumentDrafts::load($company, $paid)], $company->today()));
    expect($states)->toBe([$open => BillingState::Payable, $paid => BillingState::Paid]);

    manualPay($company, $owner, $open);
    expect(paymentJobState($company, $job))->toBe(BillingState::Paid);
});

it('stav a zbytek sady dokladů naráz: stejné jako po jednom, alokace jedním dotazem (review #1425 kolo 2 L3)', function () {
    [$company, $owner] = manualPaymentCompany();
    $job = DocumentDrafts::job($company);
    $overdue = paymentIssued($company, 120000, $job);
    $this->travel(15)->days();
    $partial = paymentIssued($company, 237500, $job);
    manualPay($company, $owner, $partial, 100000);
    $paid = paymentIssued($company, 50000, $job);
    manualPay($company, $owner, $paid);
    $draft = DocumentDrafts::create($company, job: $job);
    $documents = fn () => array_map(fn (string $id) => DocumentDrafts::load($company, $id), [$partial, $overdue, $paid, $draft]);

    $reads = 0;
    $balances = CompanyContext::run($company->id, function () use ($documents, $company, &$reads) {
        $loaded = $documents();
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'payment_allocations') ? 1 : 0;
        });

        return DocumentBilling::balances($loaded, $company->today());
    });

    expect($reads)->toBe(1)
        ->and($balances)->toBe([
            $partial => ['state' => BillingState::Payable, 'outstanding' => 137500],
            $overdue => ['state' => BillingState::Overdue, 'outstanding' => 120000],
            $paid => ['state' => BillingState::Paid, 'outstanding' => 0],
            $draft => ['state' => BillingState::None, 'outstanding' => 0],
        ])
        ->and(CompanyContext::run($company->id, fn () => array_map(
            fn ($document) => ['state' => DocumentBilling::state($document, $company->today()), 'outstanding' => DocumentBilling::outstanding($document)],
            $documents(),
        )))->toBe(array_values($balances));
});
