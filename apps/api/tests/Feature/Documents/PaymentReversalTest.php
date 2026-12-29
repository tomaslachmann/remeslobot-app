<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Jobs\Job;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\People\Person;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;

/*
 * Storno platby (#52 část C, zakladatel 23. 11. 2026): samostatná akce, vždy potvrzená kartou; platba se nemaže,
 * označí se a doklad je znovu k úhradě. Částky v haléřích: faktura 2 375 Kč je 237 500.
 */

/**
 * Firma s vlastníkem, fakturou na 2 375 Kč a platbou `$paid` haléřů na ni (`null` = celý doklad).
 *
 * @return array{company: Company, owner: User, document: string, payment: string}
 */
function reversalScene(?int $paid = 100000, string $name = 'Hájek'): array
{
    $company = Companies::create($name);
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $document = DocumentDrafts::create($company);
    CompanyActions::run($company, new IssueDocumentContent($document, lumpSum: 237500));
    $result = CompanyActions::run($company, new RecordManualPayment($document, $paid), actor: Actor::tradesman($company->id, $owner->id));

    return ['company' => $company, 'owner' => $owner, 'document' => $document, 'payment' => CompanyActions::string($result->data['payment_id'] ?? null, 'Platba nevznikla: '.$result->reason)];
}

/** @param  array{company: Company, owner: User, payment: string}  $scene */
function reversePaymentAs(array $scene, ?Actor $actor = null, ?string $payment = null): Result
{
    return CompanyActions::run($scene['company'], new ReversePayment($payment ?? $scene['payment']), actor: $actor ?? Actor::tradesman($scene['company']->id, $scene['owner']->id));
}

/** @param  array{company: Company, payment: string}  $scene */
function reversedPayment(array $scene): object
{
    return CompanyContext::run($scene['company']->id, fn () => DB::table('payments')->where('id', $scene['payment'])->first());
}

/** @param  array{company: Company, document: string}  $scene */
function reversalState(array $scene): BillingState
{
    return CompanyContext::run($scene['company']->id, fn () => DocumentBilling::state(DocumentDrafts::load($scene['company'], $scene['document']), $scene['company']->today()));
}

it('storno označí platbu, kdo a kdy, nemaže ji ani alokaci a doklad je znovu k úhradě s celou částkou', function () {
    $scene = reversalScene(null);
    expect(reversalState($scene))->toBe(BillingState::Paid);

    $result = reversePaymentAs($scene);

    $payment = reversedPayment($scene);
    expect($result->outcome)->toBe(Outcome::Ok)
        ->and($result->data)->toBe(['payment_id' => $scene['payment'], 'document_id' => $scene['document'], 'outstanding' => 237500, 'billing_state' => 'payable'])
        ->and($payment)->toMatchObject(['amount' => 237500, 'reversed_by' => $scene['owner']->id])
        ->and($payment->reversed_at)->not->toBeNull()
        ->and(CompanyActions::count($scene['company'], 'payment_allocations'))->toBe(1)
        ->and(reversalState($scene))->toBe(BillingState::Payable)
        ->and(CompanyActions::events($scene['company'], 'payment.reversed'))->toEqual([[
            'type' => 'payment.reversed',
            'aggregate_id' => $scene['payment'],
            'payload' => ['job_id' => DocumentDrafts::load($scene['company'], $scene['document'])->job_id, 'person_id' => null, 'document_id' => $scene['document']],
        ]]);
});

it('po stornu jde zapsat celý doklad znovu: stornovaná platba se do součtu nepočítá ani v databázi', function () {
    $scene = reversalScene(100000);
    reversePaymentAs($scene);

    $again = CompanyActions::run($scene['company'], new RecordManualPayment($scene['document']), actor: Actor::tradesman($scene['company']->id, $scene['owner']->id));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data)->toMatchArray(['outstanding' => 0, 'billing_state' => 'paid'])
        ->and(CompanyContext::run($scene['company']->id, fn () => (int) DB::table('payment_allocations')->sum('amount')))->toBe(337500);
});

it('druhé storno téže platby se odmítne a druhá událost nevznikne', function () {
    $scene = reversalScene();
    reversePaymentAs($scene);

    expect(reversePaymentAs($scene)->rejectionCode(''))->toBe('payment_already_reversed')
        ->and(CompanyActions::events($scene['company'], 'payment.reversed'))->toHaveCount(1);
});

it('storno smí jen vlastník: člen ani systém ne', function (Closure $actorOf) {
    $scene = reversalScene();
    $member = Companies::user();
    Companies::addMember($scene['company'], $member, 'member');

    expect(reversePaymentAs($scene, $actorOf($scene['company'], $member))->rejectionCode(''))->toBe('money_owner_only')
        ->and(reversedPayment($scene)->reversed_at)->toBeNull()
        ->and(reversalState($scene))->toBe(BillingState::Payable)
        ->and(CompanyActions::events($scene['company'], 'payment.reversed'))->toBe([]);
})->with([
    'člen' => [fn (Company $c, User $member) => Actor::tradesman($c->id, $member->id)],
    'systém' => [fn (Company $c) => Actor::system($c->id)],
]);

it('platbu cizí firmy ani neznámou platbu storno nenajde', function (Closure $paymentOf) {
    $a = reversalScene();
    $b = reversalScene(name: 'Dvořák');

    expect(fn () => reversePaymentAs($b, payment: $paymentOf($a)))->toThrow(ModelNotFoundException::class)
        ->and(reversedPayment($a)->reversed_at)->toBeNull();
})->with([
    'cizí firma' => [fn (array $a) => $a['payment']],
    'neznámé ID' => [fn () => (string) Str::uuid7()],
    'není UUID' => [fn () => 'platba-1'],
]);

it('třída rizika: storno je vždy na kartě, i s povolením oblasti; zákazník přes odkaz ne', function (Closure $actorOf, bool $granted, Verdict $verdict) {
    ['company' => $company, 'owner' => $owner] = reversalScene();
    $permissions = new class($granted) implements AreaPermissions
    {
        public function __construct(private bool $granted) {}

        public function granted(Actor $actor, string $type, array $targets, Effect $effect = Effect::Internal): bool
        {
            return $this->granted;
        }
    };

    expect(app()->make(RiskPolicy::class, ['permissions' => $permissions])->decideFor($actorOf($company, $owner), ReversePayment::class, [])->verdict)->toBe($verdict);
})->with([
    'vlastník sám' => [fn (Company $c, User $o) => Actor::tradesman($c->id, $o->id), false, Verdict::Execute],
    'Bára za vlastníka bez povolení' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), false, Verdict::Propose],
    'Bára za vlastníka s povolením' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), true, Verdict::Propose],
]);

it('zákazník přes odkaz platbu nestornuje ani s ID vlastníka', function () {
    $scene = reversalScene();

    expect(reversePaymentAs($scene, Actor::customerLink($scene['company']->id, $scene['owner']->id))->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(reversedPayment($scene)->reversed_at)->toBeNull();
});

it('databáze pustí na platbě jen označení storna, nic jiného', function (string $sql) {
    $scene = reversalScene();

    expect(fn () => CompanyActions::run($scene['company'], new RunStatement($sql, [$scene['owner']->id, $scene['payment']])))->toThrow(QueryException::class)
        ->and(reversedPayment($scene))->toMatchObject(['amount' => 100000, 'reversed_at' => null, 'reversed_by' => null]);
})->with([
    'storno se změnou částky' => ['update payments set reversed_at = now(), reversed_by = ?, amount = 1 where id = ?'],
    'storno se změnou původu' => ["update payments set reversed_at = now(), reversed_by = ?, told_at = now() - interval '1 day' where id = ?"],
    'storno bez toho, kdo' => ['update payments set reversed_at = now() where reversed_by is distinct from ? and id = ?'],
    'kdo bez storna' => ['update payments set reversed_by = ? where id = ?'],
]);

it('stornovanou platbu databáze nevrátí, nestornuje znovu ani nesmaže', function (string $sql) {
    $scene = reversalScene();
    reversePaymentAs($scene);
    $before = reversedPayment($scene);

    expect(fn () => CompanyActions::run($scene['company'], new RunStatement($sql, [$scene['payment']])))->toThrow(QueryException::class, 'payment_is_immutable')
        ->and(reversedPayment($scene))->toEqual($before);
})->with([
    'zrušení storna' => ['update payments set reversed_at = null, reversed_by = null where id = ?'],
    'nové datum storna' => ["update payments set reversed_at = now() + interval '1 hour' where id = ?"],
    'smazání' => ['delete from payments where id = ?'],
]);

it('alokaci na stornovanou platbu databáze nepřijme', function () {
    $scene = reversalScene();
    reversePaymentAs($scene);
    $other = DocumentDrafts::issuedWithLine($scene['company']);

    expect(fn () => CompanyActions::run($scene['company'], new RunStatement(
        'insert into payment_allocations (id, company_id, payment_id, document_id, amount) values (?, ?, ?, ?, 1)',
        [(string) Str::uuid7(), $scene['company']->id, $scene['payment'], $other],
    )))->toThrow(QueryException::class, 'allocation_to_reversed_payment');
});

it('storno po splatnosti: doklad je zase po splatnosti s celou částkou a zakázka má otevřený doklad (review #1435 S1)', function () {
    $scene = reversalScene(null);
    $job = DocumentDrafts::load($scene['company'], $scene['document'])->job_id;
    $this->travel(15)->days();

    expect(reversePaymentAs($scene)->ok())->toBeTrue()
        ->and(reversalState($scene))->toBe(BillingState::Overdue)
        ->and(CompanyContext::run($scene['company']->id, fn () => [
            DocumentBilling::outstanding(DocumentDrafts::load($scene['company'], $scene['document'])),
            DocumentBilling::hasOpen($job, $scene['company']->today()),
        ]))->toBe([237500, true]);
});

it('dvě platby 1 000 + 1 375 Kč, storno té za 1 000: zbývá 1 000 Kč, k úhradě, a platba 1 500 Kč se odmítne (review #1435 S1)', function () {
    $scene = reversalScene(100000);
    $owner = Actor::tradesman($scene['company']->id, $scene['owner']->id);
    expect(CompanyActions::run($scene['company'], new RecordManualPayment($scene['document'], 137500), actor: $owner)->ok())->toBeTrue()
        ->and(reversalState($scene))->toBe(BillingState::Paid);

    expect(reversePaymentAs($scene)->ok())->toBeTrue()
        ->and(reversalState($scene))->toBe(BillingState::Payable)
        ->and(CompanyContext::run($scene['company']->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($scene['company'], $scene['document']))))->toBe(100000)
        ->and(CompanyActions::run($scene['company'], new RecordManualPayment($scene['document'], 150000), actor: $owner)->rejectionCode(''))->toBe('allocation_exceeds_document');
});

it('stálý zákazník: po stornu platby jedné ze dvou zaplacených zakázek je zase nový (review #1435 S1)', function () {
    $scene = reversalScene(null);
    $job = DocumentDrafts::load($scene['company'], $scene['document'])->job_id;
    $person = (string) CompanyContext::run($scene['company']->id, fn () => Job::query()->whereKey($job)->value('customer_person_id'));
    $second = DocumentDrafts::create($scene['company'], job: Jobs::create($scene['company'], $person));
    CompanyActions::run($scene['company'], new IssueDocumentContent($second, lumpSum: 50000));
    expect(CompanyActions::run($scene['company'], new RecordManualPayment($second, null), actor: Actor::tradesman($scene['company']->id, $scene['owner']->id))->ok())->toBeTrue();
    $groups = fn () => CompanyContext::run($scene['company']->id, fn () => PersonGroups::of(Person::query()->findOrFail($person)));
    expect($groups())->toBe([PersonGroup::Regular]);

    reversePaymentAs($scene);

    expect($groups())->toBe([PersonGroup::New]);
});

it('zaplaceno celé 2 375 Kč, dobropis −500 Kč, storno platby: zbývá 1 875 Kč a balances() souhlasí s outstanding (#52 × #54)', function () {
    $company = Companies::create('Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    $invoice = CreditNotes::invoice($company, [...CreditNotes::INVOICE, 'lines' => [
        ['description' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => 187500, 'vat_mode' => 'non_payer', 'vat_code' => null],
        ['description' => 'Práce', 'quantity' => '1.000', 'unit' => 'hour', 'unit_price' => 50000, 'vat_mode' => 'non_payer', 'vat_code' => null],
    ]]);
    $paid = CompanyActions::run($company, new RecordManualPayment($invoice, null), actor: Actor::tradesman($company->id, $owner->id));
    expect($paid->data['outstanding'] ?? null)->toBe(0)
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1')], -50000)->ok())->toBeTrue();
    $scene = ['company' => $company, 'owner' => $owner, 'document' => $invoice, 'payment' => CompanyActions::string($paid->data['payment_id'] ?? null, 'Platba nevznikla.')];

    expect(reversePaymentAs($scene)->data['outstanding'] ?? null)->toBe(187500);

    [$outstanding, $balance] = CompanyContext::run($company->id, function () use ($company, $invoice) {
        $document = DocumentDrafts::load($company, $invoice);

        return [DocumentBilling::outstanding($document), DocumentBilling::balances([$document], $company->today())[$invoice]];
    });
    expect($outstanding)->toBe(187500)
        ->and($balance)->toBe(['state' => reversalState($scene), 'outstanding' => $outstanding])
        ->and($balance['state'])->not->toBe(BillingState::Paid);
});
