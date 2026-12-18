<?php

use App\Domain\Actions\Actor;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\ApiContract;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Users\SignIns;

/*
 * Šev 1 (#293, díl A): přihrádka Peníze přes `GET /drawer/money` (návrh 10c, příběh 136). Peníze počítá kód ze stavu
 * úhrady (`DocumentBilling`) a zapečetěných částek, aplikace je jen ukáže. Faktury mají splatnost 14 dní; částky
 * v haléřích. Dnes je 20. 12. 2026.
 *
 * | Faktura | Vystavena | Částka | Co se stalo | 20. 12. |
 * |---|---|---|---|---|
 * | A Novák | 10. 11. | 2 375 Kč | zaplaceno 1 000 Kč 12. 11. | po splatnosti 26 dní, zbývá 1 375 Kč, mimo měsíc |
 * | B Dvořák | 1. 12. | 4 800 Kč | zaplaceno celé 5. 12. | uhrazená |
 * | C Novák | 1. 12. | 1 200 Kč | 2 připomínky (15. 12. a 18. 12.), stažená se nepočítá | po splatnosti 5 dní |
 * | D Svoboda | 10. 12. | 3 000 Kč | dobropis 500 Kč, platba 200 Kč, platba 300 Kč stornovaná | k úhradě, zbývá 2 300 Kč |
 * | F Malý (bez zakázky) | 12. 12. | 600 Kč | zaplaceno celé 13. 12., pak dobropis 100 Kč | uhrazená s přeplatkem |
 * | koncept | – | – | nevystavený | nikde |
 *
 * Náklady: prosinec 1 500 Kč a 40 EUR, listopad 99,99 Kč.
 */

uses(CleanDatabase::class);

/** Přihrádka Peníze, jak ji čte přihlášený řemeslník. */
function drawerMoney(mixed $test, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/money');
}

beforeEach(function () {
    $this->travelTo('2026-11-10 09:00:00');
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->tradesman = Actor::tradesman($this->company, $this->user->id);
    $this->issue = function (string $job, int $payable): string {
        $id = DocumentDrafts::create($this->firm, job: $job);
        expect(CompanyActions::run($this->firm, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();

        return $id;
    };
    $this->pay = function (string $invoice, ?int $amount): string {
        $result = CompanyActions::run($this->firm, new RecordManualPayment($invoice, $amount), actor: $this->tradesman);
        expect($result->ok())->toBeTrue((string) $result->reason);

        return (string) $result->data['payment_id'];
    };
    $this->credit = fn (string $invoice, int $amount) => expect(CreditNotes::issue($this->firm, $invoice, [CreditNotes::amount(1, $amount)], -$amount)->ok())->toBeTrue();
    $this->cost = fn (string $on, int $total, string $currency) => CompanyActions::run($this->firm, new RecordCost(CostOrigin::Spoken, null, null, null, $on, $total, $currency, null, [], 'materiál'), actor: $this->tradesman);

    $this->novakJob = DocumentDrafts::job($this->firm);
    $this->novak = Jobs::load($this->firm, $this->novakJob)->customer_person_id;
    $this->dvorak = People::create($this->firm, 'Petr Dvořák', '+420777888999');
    $this->svoboda = People::create($this->firm, 'Eva Svobodová', '+420777100300');
    $this->maly = People::create($this->firm, 'Karel Malý', '+420777100400');

    $this->a = ($this->issue)($this->novakJob, 237500);
    $this->travelTo('2026-11-12 09:00:00');
    $this->paidA = ($this->pay)($this->a, 100000);

    $this->travelTo('2026-12-01 09:00:00');
    $this->b = ($this->issue)(Jobs::create($this->firm, $this->dvorak, 'Oprava parket'), 480000);
    $this->c = ($this->issue)($this->novakJob, 120000);
    $this->travelTo('2026-12-05 09:00:00');
    $this->paidB = ($this->pay)($this->b, null);

    $this->travelTo('2026-12-10 09:00:00');
    $this->d = ($this->issue)(Jobs::create($this->firm, $this->svoboda, 'Podlaha'), 300000);
    ($this->credit)($this->d, 50000);
    $this->travelTo('2026-12-11 09:00:00');
    $this->paidD = ($this->pay)($this->d, 20000);
    $reversed = ($this->pay)($this->d, 30000);
    expect(CompanyActions::run($this->firm, new ReversePayment($reversed), actor: $this->tradesman)->ok())->toBeTrue();

    $this->travelTo('2026-12-12 09:00:00');
    $this->f = ($this->issue)(Jobs::create($this->firm, $this->maly, 'Dveře'), 60000);
    $this->travelTo('2026-12-13 09:00:00');
    $this->paidF = ($this->pay)($this->f, null);
    ($this->credit)($this->f, 10000);
    // Faktura bez zakázky (ADR 0002); dobropis zůstane u zakázky a fakturu opravuje dál.
    PersonDocuments::move($this->firm, $this->f, $this->maly);
    DocumentDrafts::create($this->firm, job: $this->novakJob);

    ($this->cost)('2026-12-03', 150000, 'CZK');
    ($this->cost)('2026-12-04', 4000, 'EUR');
    ($this->cost)('2026-11-30', 9999, 'CZK');

    // Dvě připomínky k C odešly, třetí čeká stažená.
    $room = CreditNotes::room($this->firm, $this->c);
    $reminder = CompanyContext::run($this->company, fn () => app(MessageTemplates::class)->render(InvoiceReminderTemplate::NAME, RemindableInvoice::claim(RemindableInvoice::find($this->c), LocalDate::fromString('2026-12-16'))));
    foreach ([['first', 'sent', '2026-12-15'], ['second', 'sent', '2026-12-18'], ['third', 'withdrawn', '2026-12-19']] as [$key, $status, $day]) {
        $sent = Outbound::queued($this->firm, Outbound::send($this->firm, $room, $reminder, InitiatedBy::Assistant, key: ReminderMessageKey::of("test:{$key}", $this->c)));
        Dossiers::patchMessage($sent->id, ['status' => $status, 'local_date' => $day]);
    }
    $this->travelTo('2026-12-20 09:00:00');
});

it('souhrn měsíce: vyfakturováno, čeká a po splatnosti z faktur měsíce, zaplaceno podle dne platby bez storna; náklady měsíce v CZK', function () {
    $money = drawerMoney($this)->assertOk();

    ApiContract::matches($money, 'GET', '/companies/{company}/drawer/money');
    expect($money->json('month'))->toBe([
        'month' => '2026-12',
        'from' => '2026-12-01',
        'to' => '2026-12-31',
        'currency' => 'CZK',
        'invoiced' => 960000,
        'paid' => 560000,
        'waiting' => 230000,
        'overdue' => 120000,
        'invoices_count' => 4,
        'costs' => ['spent' => 150000, 'count' => 1],
    ]);
});

it('zaplaceno jsou peníze, které přišly v měsíci, i na fakturu z minulého měsíce; dobropis na ni souhrn faktur nemění', function () {
    // Platba 20. 12. na listopadovou fakturu A se do prosince počítá (zakladatel 18. 12.: „Podle data platby“),
    // listopadová platba na A ne. Prosincový dobropis na A souhrn prosincových faktur nemění.
    ($this->pay)($this->a, 50000);
    ($this->credit)($this->a, 10000);

    $month = drawerMoney($this)->assertOk()->json('month');

    expect($month)->toMatchArray(['invoiced' => 960000, 'paid' => 610000, 'waiting' => 230000, 'overdue' => 120000, 'invoices_count' => 4]);
});

it('měsíc i den platby jsou v čase firmy: 31. 12. ve 23:30 UTC je v Praze už leden', function () {
    // 22:30 UTC je v Praze ještě 31. 12.: ta platba patří do prosince, ne do ledna.
    $this->travelTo('2026-12-31 22:30:00');
    ($this->pay)($this->a, 5000);
    $this->travelTo('2026-12-31 23:30:00');
    $paid = ($this->pay)($this->a, 10000);

    $money = drawerMoney($this)->assertOk()->json();

    expect($money['month'])->toMatchArray(['month' => '2027-01', 'from' => '2027-01-01', 'to' => '2027-01-31', 'invoiced' => 0, 'paid' => 10000, 'invoices_count' => 0])
        ->and($money['recent_payments'][0])->toMatchArray(['payment' => "payments/{$paid}", 'paid_on' => '2027-01-01']);
});

it('kdo dluží: otevřené faktury i z minulého měsíce, napřed po splatnosti, se zákazníkem, zbytkem a připomínkami', function () {
    $debtors = drawerMoney($this)->assertOk()->json('debtors');

    expect($debtors)->toBe([
        [
            'invoice' => "invoices/{$this->a}", 'number' => '2026000001', 'buyer' => 'Jan Novák', 'customer' => "people/{$this->novak}",
            'payable' => 237500, 'outstanding' => 137500, 'due_date' => '2026-11-24', 'billing_state' => 'overdue',
            'days_overdue' => 26, 'reminders_sent' => 0, 'last_reminder_on' => null,
        ],
        [
            'invoice' => "invoices/{$this->c}", 'number' => '2026000003', 'buyer' => 'Jan Novák', 'customer' => "people/{$this->novak}",
            'payable' => 120000, 'outstanding' => 120000, 'due_date' => '2026-12-15', 'billing_state' => 'overdue',
            'days_overdue' => 5, 'reminders_sent' => 2, 'last_reminder_on' => '2026-12-18',
        ],
        [
            'invoice' => "invoices/{$this->d}", 'number' => '2026000004', 'buyer' => 'Eva Svobodová', 'customer' => "people/{$this->svoboda}",
            'payable' => 300000, 'outstanding' => 230000, 'due_date' => '2026-12-24', 'billing_state' => 'payable',
            'days_overdue' => null, 'reminders_sent' => 0, 'last_reminder_on' => null,
        ],
    ]);
});

it('naposledy zaplaceno: platné platby od nejnovější s fakturou a zákazníkem i bez zakázky, stornovaná ne', function () {
    $recent = drawerMoney($this)->assertOk()->json('recent_payments');

    expect(array_column($recent, 'payment'))->toBe(["payments/{$this->paidF}", "payments/{$this->paidD}", "payments/{$this->paidB}", "payments/{$this->paidA}"])
        ->and($recent[0])->toBe([
            'payment' => "payments/{$this->paidF}", 'paid_on' => '2026-12-13', 'amount' => 60000, 'currency' => 'CZK', 'source' => 'manual',
            'invoices' => [['invoice' => "invoices/{$this->f}", 'number' => '2026000005', 'buyer' => 'Karel Malý', 'customer' => "people/{$this->maly}", 'allocated' => 60000]],
        ])
        ->and(array_column($recent, 'amount'))->toBe([60000, 20000, 480000, 100000]);
});

it('nejvýš pět posledních plateb', function () {
    foreach (range(1, 3) as $day) {
        $this->travelTo("2026-12-2{$day} 09:00:00");
        ($this->pay)($this->d, 1000);
    }

    expect(drawerMoney($this)->assertOk()->json('recent_payments'))->toHaveCount(5);
});

/** Dlaždice Peníze v šuplíku firmy, jak ji čte přihlášený řemeslník. */
function moneyTile(mixed $test, ?string $token = null, ?string $company = null): array
{
    $drawer = $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer')->assertOk();
    ApiContract::matches($drawer, 'GET', '/companies/{company}/drawer');

    return collect($drawer->json('sections'))->firstWhere('name', 'money');
}

it('dlaždice Peníze nese počet otevřených faktur, dlužnou částku a počet po splatnosti', function () {
    // A zbývá 1 375 Kč a C 1 200 Kč po splatnosti, D 2 300 Kč k úhradě; stejný součet jako „kdo dluží“.
    $debtors = drawerMoney($this)->assertOk()->json('debtors');

    expect(moneyTile($this))->toBe(['name' => 'money', 'count' => 3, 'figures' => ['owed' => 487500, 'overdue_count' => 2]])
        ->and(array_sum(array_column($debtors, 'outstanding')))->toBe(487500);
});

it('dlužná částka je zbytek: částečná platba, dobropis i stornovaná platba se počítají, uhrazená faktura ne', function () {
    ($this->pay)($this->d, 100000);
    expect(moneyTile($this)['figures'])->toBe(['owed' => 387500, 'overdue_count' => 2]);

    ($this->pay)($this->c, null);
    expect(moneyTile($this))->toMatchArray(['count' => 2, 'figures' => ['owed' => 267500, 'overdue_count' => 1]]);
});

it('stornovaná platba dluh vrátí', function () {
    $payment = ($this->pay)($this->c, null);
    expect(moneyTile($this)['figures']['owed'])->toBe(367500);

    expect(CompanyActions::run($this->firm, new ReversePayment($payment), actor: $this->tradesman)->ok())->toBeTrue();
    expect(moneyTile($this)['figures'])->toBe(['owed' => 487500, 'overdue_count' => 2]);
});

it('součet dluhu, který se nevejde do bigint, nesmí shodit šuplík: dlaždice Peníze zůstane s počtem a bez částky', function () {
    // Zásah do dat mimo aplikaci (příkaz vlastníka bez triggeru neměnnosti): dva doklady po 5 · 10^18 haléřů se do bigint nevejdou.
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table documents disable trigger document_immutable');
    try {
        foreach ([$this->a, $this->c] as $invoice) {
            $owner->update("update documents set totals = jsonb_set(totals, '{payable}', '5000000000000000000') where id = ?", [$invoice]);
        }
    } finally {
        $owner->statement('alter table documents enable trigger document_immutable');
    }
    $exceptions = Exceptions::fake();

    $drawer = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/drawer")->assertOk();

    expect(collect($drawer->json('sections'))->firstWhere('name', 'money'))->toBe(['name' => 'money', 'count' => 3])
        ->and(collect($drawer->json('sections'))->pluck('name')->all())->toContain('jobs', 'people');
    $exceptions->assertReported(LogicException::class);
});

it('po splatnosti je podle dne firmy: den splatnosti ještě po splatnosti není, další den už ano', function () {
    // D je vystavena 10. 12. se splatností 24. 12.
    $this->travelTo('2026-12-24 12:00:00');
    expect(moneyTile($this)['figures']['overdue_count'])->toBe(2);

    $this->travelTo('2026-12-25 00:30:00');
    expect(moneyTile($this)['figures']['overdue_count'])->toBe(3);
});

it('cizí firma má vlastní dlaždici: naše faktury v ní nejsou', function () {
    $other = CompanyDetailsApi::owner($this);

    expect(moneyTile($this, $other['token'], $other['company']))->toBe(['name' => 'money', 'count' => 0, 'figures' => ['owed' => 0, 'overdue_count' => 0]]);
});

it('prázdná firma: nuly, nikdo nedluží, nic nepřišlo', function () {
    $other = CompanyDetailsApi::owner($this);

    $money = drawerMoney($this, $other['token'], $other['company'])->assertOk();

    expect($money->json('month'))->toMatchArray(['invoiced' => 0, 'paid' => 0, 'waiting' => 0, 'overdue' => 0, 'invoices_count' => 0, 'costs' => ['spent' => 0, 'count' => 0]])
        ->and($money->json('debtors'))->toBe([])
        ->and($money->json('recent_payments'))->toBe([]);
    ApiContract::matches($money, 'GET', '/companies/{company}/drawer/money');
});

it('cizí firma je 404 a bez tokenu 401', function () {
    $other = CompanyDetailsApi::owner($this);

    drawerMoney($this, company: $other['company'])->assertNotFound();
    $this->withoutToken()->getJson("/api/companies/{$this->company}/drawer/money")->assertUnauthorized();
});

it('finance jen vlastník: členovi je přihrádka odmítnutí records_owner_only a dlaždice bez údaje (#52 B2)', function () {
    $memberToken = SignIns::newUser($this);
    Companies::addMember($this->firm, (new User)->forceFill(['id' => (string) app(AccessTokens::class)->userId($memberToken)]), 'member');

    expect(drawerMoney($this, $memberToken)->assertUnprocessable()->json('code'))->toBe('records_owner_only');
    $sections = $this->withToken($memberToken)->getJson("/api/companies/{$this->company}/drawer")->assertOk()->json('sections');
    expect(collect($sections)->firstWhere('name', 'money'))->toBe(['name' => 'money']);
});
