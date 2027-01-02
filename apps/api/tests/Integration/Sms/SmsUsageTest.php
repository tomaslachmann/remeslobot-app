<?php

use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Sms\Drivers\Vonage\Usage\VonageReceiptUsage;
use App\Domain\Sms\Usage\ProviderUsage;
use App\Domain\Sms\Usage\SmsUsage;
use App\Domain\Sms\Usage\SmsUsages;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Měření odchozích SMS na firmu (#1035): počet částí a cena z doručenky, souhrn za měsíc. Jen sleduje,
 * nic neomezuje. Doručenku nahrává tělo z dokumentace Messages API (`usage`, `sms.count_total`).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** @return array<string, mixed> nahraná doručenka Vonage s cenou a dvěma částmi */
function usageReceipt(array $overrides = []): array
{
    return [
        'channel' => 'sms',
        'message_uuid' => (string) Str::uuid(),
        'status' => 'delivered',
        'client_ref' => 'x:1',
        'usage' => ['currency' => 'EUR', 'price' => '0.1178'],
        'sms' => ['count_total' => '2'],
        ...$overrides,
    ];
}

/** @return list<SmsUsage> */
function usageRows(string $companyId): array
{
    return SmsUsage::on(Connections::OWNER)->where('company_id', $companyId)->get()->all();
}

it('po doručence s cenou má zpráva uloženou cenu, měnu a počet částí z doručenky', function () {
    $a = Companies::create('Hájek podlahy');
    $usages = app(SmsUsages::class);

    $usages->recordSent($a->id, 'm1:1', 'Dobrý den');
    $usages->recordReceipt($a->id, 'm1:1', VonageReceiptUsage::fromPayload(usageReceipt()));

    $rows = usageRows($a->id);
    expect($rows)->toHaveCount(1)
        ->and($rows[0])->reference->toBe('m1:1')->parts->toBe(2)->parts_source->toBe('provider')
        ->price_micro->toBe(117800)->currency->toBe('EUR');
});

it('odeslání spočítá části z textu a doručence bez počtu je nechá', function () {
    $a = Companies::create('Hájek podlahy');
    $usages = app(SmsUsages::class);

    $usages->recordSent($a->id, 'm1:1', mb_substr(str_repeat('Dobrý den, přijedu zítra v osm. ', 8), 0, 250));
    $usages->recordReceipt($a->id, 'm1:1', VonageReceiptUsage::fromPayload(usageReceipt(['sms' => null])));

    expect(usageRows($a->id)[0])->parts->toBe(4)->parts_source->toBe('computed')->price_micro->toBe(117800);
});

it('doručenka před zápisem odeslání nic nepřepíše, opakovaná doručenka nic nepřičte podruhé', function () {
    $a = Companies::create('Hájek podlahy');
    $usages = app(SmsUsages::class);
    $receipt = VonageReceiptUsage::fromPayload(usageReceipt());

    $usages->recordReceipt($a->id, 'm1:1', $receipt);
    $usages->recordSent($a->id, 'm1:1', 'Dobrý den');
    $usages->recordReceipt($a->id, 'm1:1', $receipt);

    $rows = usageRows($a->id);
    expect($rows)->toHaveCount(1)->and($rows[0])->parts->toBe(2)->parts_source->toBe('provider')->price_micro->toBe(117800);
});

it('doručenka bez ceny nebo s nesmyslnou cenou počet částí uloží a cenu nechá prázdnou', function (?array $usage) {
    $a = Companies::create('Hájek podlahy');

    app(SmsUsages::class)->recordReceipt($a->id, 'm1:1', VonageReceiptUsage::fromPayload(usageReceipt(['usage' => $usage])));

    expect(usageRows($a->id)[0])->parts->toBe(2)->price_micro->toBeNull()->currency->toBeNull();
})->with([[null], [[]], [['currency' => 'EUR']], [['price' => '0.01']], [['currency' => 'EUR', 'price' => 'zdarma']], [['currency' => 'EURO', 'price' => '0.01']]]);

it('doručenka s nesmyslným počtem částí ho nepřebere', function (mixed $count) {
    expect(VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => $count]])))->toEqual(new ProviderUsage(null, 117800, 'EUR'));
})->with(['0', '-1', 'x', '', null, 2.5]);

it('zpráva odeslaná přes dispečera má části spočítané z textu', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');

    Outbound::dispatch('2026-11-03 10:01');

    $rows = usageRows($a->id);
    expect($rows)->toHaveCount(1)->and($rows[0])->reference->toBe("{$message->id}:1")->parts_source->toBe('computed')->price_micro->toBeNull();
});

it('nesmyslná doručenka a příliš dlouhá reference nevyhodí výjimku', function () {
    $a = Companies::create('Hájek podlahy');
    $usages = app(SmsUsages::class);

    $usages->recordReceipt($a->id, 'm1:1', VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => '99999'], 'usage' => ['currency' => 'EUR', 'price' => '99999999999999999999']])));
    $usages->recordReceipt($a->id, str_repeat('x', 81), VonageReceiptUsage::fromPayload(usageReceipt()));
    $usages->recordSent($a->id, str_repeat('x', 81), 'Dobrý den');

    $rows = usageRows($a->id);
    expect($rows)->toHaveCount(1)->and($rows[0])->reference->toBe('m1:1')->parts->toBeNull()->price_micro->toBeNull();
    expect(VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => '32768']]))->parts)->toBeNull()
        ->and(VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => '255']]))->parts)->toBe(255)
        ->and(VonageReceiptUsage::fromPayload(usageReceipt(['usage' => ['currency' => 'EUR', 'price' => '99999999999999999999']]))->priceMicro)->toBeNull();
});

it('chyba zápisu měření nezmění výsledek odeslání, jen se nahlásí', function () {
    Exceptions::fake();
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table sms_usages add constraint sms_usages_test_fail check (false) not valid');

    try {
        Outbound::dispatch('2026-11-03 10:01');
    } finally {
        $owner->statement('alter table sms_usages drop constraint sms_usages_test_fail');
    }

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Sent)->and(usageRows($a->id))->toBe([]);
    Exceptions::assertReported(QueryException::class);
});

it('firma vidí jen svá měření', function () {
    [$a, $b] = Companies::two();
    app(SmsUsages::class)->recordReceipt($a->id, 'm1:1', VonageReceiptUsage::fromPayload(usageReceipt()));

    $seenByB = CompanyContext::run($b->id, fn () => DB::table('sms_usages')->count());
    $seenByA = CompanyContext::run($a->id, fn () => DB::table('sms_usages')->count());

    expect($seenByB)->toBe(0)->and($seenByA)->toBe(1);
});

it('souhrn za měsíc ukáže na firmu počet SMS, částí a cenu, bez čísel a textů', function () {
    [$a, $b] = Companies::two();
    $usages = app(SmsUsages::class);
    $usages->recordReceipt($a->id, 'a1:1', VonageReceiptUsage::fromPayload(usageReceipt()));
    $usages->recordReceipt($a->id, 'a2:1', VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => '1'], 'usage' => ['currency' => 'EUR', 'price' => '0.0589']])));
    $usages->recordSent($a->id, 'a3:1', 'Ještě bez doručenky');
    $usages->recordReceipt($b->id, 'b1:1', VonageReceiptUsage::fromPayload(usageReceipt(['sms' => ['count_total' => '3']])));
    $usages->recordSent($b->id, 'b0:1', 'Loni');
    // Den zprávy dává hodina databáze, ne testu: test ho nastaví sám. V Praze je už 1. 1., v UTC ještě 31. 12.
    $this->travelTo(CarbonImmutable::parse('2026-12-31 23:30', 'UTC'));
    $rows = DB::connection(Connections::OWNER)->table('sms_usages');
    $rows->clone()->update(['local_date' => '2027-01-01']);
    // Minulý měsíc se do letošního souhrnu nepočítá.
    $rows->clone()->where('reference', 'b0:1')->update(['local_date' => '2026-12-31']);

    $exit = Artisan::call('sms:usage');
    $output = Artisan::output();

    expect($exit)->toBe(0)
        ->and($output)->toContain($a->id)->toContain($b->id)
        ->and($output)->toMatch('/'.$a->id.'\s+\|\s+3\s+\|\s+4\s+\|\s+0\.176700 EUR\s+\|\s+1\s/')
        ->and($output)->toMatch('/'.$b->id.'\s+\|\s+1\s+\|\s+3\s+\|\s+0\.117800 EUR\s+\|\s+0\s/')
        ->and($output)->not->toContain('+420')->not->toContain('Ještě bez doručenky');
});

it('souhrn odmítne měsíc v jiném tvaru', function () {
    expect(Artisan::call('sms:usage', ['month' => '12/2026']))->toBe(1);
});
