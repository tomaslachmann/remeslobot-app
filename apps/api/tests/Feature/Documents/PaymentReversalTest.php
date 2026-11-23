<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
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
use Tests\Support\Documents\DocumentDrafts;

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
function reverse(array $scene, ?Actor $actor = null, ?string $payment = null): Result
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

    $result = reverse($scene);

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
            'payload' => ['job_id' => DocumentDrafts::load($scene['company'], $scene['document'])->job_id, 'document_id' => $scene['document']],
        ]]);
});

it('po stornu jde zapsat celý doklad znovu: stornovaná platba se do součtu nepočítá ani v databázi', function () {
    $scene = reversalScene(100000);
    reverse($scene);

    $again = CompanyActions::run($scene['company'], new RecordManualPayment($scene['document']), actor: Actor::tradesman($scene['company']->id, $scene['owner']->id));

    expect($again->outcome)->toBe(Outcome::Ok)
        ->and($again->data)->toMatchArray(['outstanding' => 0, 'billing_state' => 'paid'])
        ->and(CompanyContext::run($scene['company']->id, fn () => (int) DB::table('payment_allocations')->sum('amount')))->toBe(337500);
});

it('druhé storno téže platby se odmítne a druhá událost nevznikne', function () {
    $scene = reversalScene();
    reverse($scene);

    expect(reverse($scene)->rejectionCode(''))->toBe('payment_already_reversed')
        ->and(CompanyActions::events($scene['company'], 'payment.reversed'))->toHaveCount(1);
});

it('storno smí jen vlastník: člen ani systém ne', function (Closure $actorOf) {
    $scene = reversalScene();
    $member = Companies::user();
    Companies::addMember($scene['company'], $member, 'member');

    expect(reverse($scene, $actorOf($scene['company'], $member))->rejectionCode(''))->toBe('money_owner_only')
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

    expect(fn () => reverse($b, payment: $paymentOf($a)))->toThrow(ModelNotFoundException::class)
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

        public function granted(Actor $actor, string $type, ?string $personId): bool
        {
            return $this->granted;
        }
    };

    expect(app()->make(RiskPolicy::class, ['permissions' => $permissions])->decide($actorOf($company, $owner), ReversePayment::class)->verdict)->toBe($verdict);
})->with([
    'vlastník sám' => [fn (Company $c, User $o) => Actor::tradesman($c->id, $o->id), false, Verdict::Execute],
    'Bára za vlastníka bez povolení' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), false, Verdict::Propose],
    'Bára za vlastníka s povolením' => [fn (Company $c, User $o) => Actor::assistantFor($c->id, $o->id), true, Verdict::Propose],
]);

it('zákazník přes odkaz platbu nestornuje ani s ID vlastníka', function () {
    $scene = reversalScene();

    expect(reverse($scene, Actor::customerLink($scene['company']->id, $scene['owner']->id))->outcome)->toBe(Outcome::Rejected)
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
    reverse($scene);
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
    reverse($scene);
    $other = DocumentDrafts::issuedWithLine($scene['company']);

    expect(fn () => CompanyActions::run($scene['company'], new RunStatement(
        'insert into payment_allocations (id, company_id, payment_id, document_id, amount) values (?, ?, ?, ?, 1)',
        [(string) Str::uuid7(), $scene['company']->id, $scene['payment'], $other],
    )))->toThrow(QueryException::class, 'allocation_to_reversed_payment');
});
