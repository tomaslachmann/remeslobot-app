<?php

use App\Domain\Actions\Actor;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;

/*
 * Čtení událostí podle typu, payloadu a agregátu (`EventLog::matching()`, #1511): jen daný typ, jen shoda textových polí
 * payloadu, jen daný agregát, od nejstarší, s limitem a jen ve firmě z kontextu.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    $this->pay = function () {
        ['company' => $id, 'user' => $user] = CompanyDetailsApi::owner($this);
        $company = Companies::find($id);
        $invoice = CreditNotes::invoice($company);
        $paid = CompanyActions::run($company, new RecordManualPayment($invoice, null, null), actor: Actor::tradesman($id, $user->id));
        expect($paid->ok())->toBeTrue((string) $paid->reason);

        return [$id, $invoice, (string) $paid->data['payment_id']];
    };
    $this->matching = fn (string $company, string $type, array $payload = [], ?string $aggregate = null, ?int $limit = null): array => CompanyContext::run(
        $company,
        fn () => array_map(fn ($event) => $event->aggregateId, app(EventLog::class)->matching($type, $payload, $aggregate, $limit)),
    );
});

it('podle payloadu najde jen platby daného dokladu, jen daného typu', function () {
    [$company, $invoice, $payment] = ($this->pay)();

    expect(($this->matching)($company, PaymentRecorded::class, ['document_id' => $invoice]))->toBe([$payment])
        ->and(($this->matching)($company, PaymentReversed::class, ['document_id' => $invoice]))->toBe([])
        ->and(($this->matching)($company, PaymentRecorded::class, ['document_id' => (string) Str::uuid7()]))->toBe([]);
});

it('podle agregátu a s limitem', function () {
    [$company, , $payment] = ($this->pay)();

    expect(($this->matching)($company, PaymentRecorded::class, aggregate: $payment, limit: 1))->toBe([$payment])
        ->and(($this->matching)($company, PaymentRecorded::class, aggregate: (string) Str::uuid7()))->toBe([])
        ->and(($this->matching)($company, PaymentRecorded::class, limit: 0))->toBe([]);
});

it('cizí firma události nevidí', function () {
    [, $invoice] = ($this->pay)();
    [$other] = ($this->pay)();

    expect(($this->matching)($other, PaymentRecorded::class, ['document_id' => $invoice]))->toBe([]);
});

it('název pole, který není identifikátor, je chyba', function () {
    [$company] = ($this->pay)();

    expect(fn () => ($this->matching)($company, PaymentRecorded::class, ["x' or '1'='1" => 'a']))->toThrow(InvalidArgumentException::class);
});
