<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Druh záznamu `payments` (#850): vlastník v šuplíku vidí platby, které zapsal, i stornované (platba se nemaže, jen
 * stornuje). Finance jen majitel (zakladatel 9. 11. 2026): člen ani Hlídač platby nečtou a dostanou důvod. Částky
 * v haléřích; dnes je 10. 11. 2026.
 */

uses(CleanDatabase::class);

/*
 * Firma s vlastníkem, fakturou Jana Nováka (2 375 Kč) se dvěma platbami (1 000 Kč 6. 11., 500 Kč 8. 11., druhá
 * stornovaná) a fakturou Petra Dvořáka (4 800 Kč) s platbou celé částky 9. 11.
 */
beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->novakJob = DocumentDrafts::job($this->company);
    $this->novakPerson = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->novakJob)->value('customer_person_id'));
    $dvorakJob = Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420777888999'), 'Oprava parket');
    $issue = function (string $id, int $payable): string {
        expect(CompanyActions::run($this->company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();

        return $id;
    };
    $this->novakInvoice = $issue(DocumentDrafts::create($this->company, job: $this->novakJob), 237500);
    $this->dvorakInvoice = $issue(DocumentDrafts::create($this->company, job: $dvorakJob), 480000);
    $this->asTradesman = Actor::tradesman($this->company->id, $this->owner->id);
    $pay = function (string $invoice, ?int $amount, string $day) {
        test()->travelTo(Appointments::at("{$day} 10:00"));
        $result = CompanyActions::run($this->company, new RecordManualPayment($invoice, $amount), actor: $this->asTradesman);
        expect($result->ok())->toBeTrue((string) $result->reason);

        return (string) $result->data['payment_id'];
    };
    $this->first = $pay($this->novakInvoice, 100000, '2026-11-06');
    $this->second = $pay($this->novakInvoice, 50000, '2026-11-08');
    $this->dvorak = $pay($this->dvorakInvoice, null, '2026-11-09');
    expect(CompanyActions::run($this->company, new ReversePayment($this->second), actor: $this->asTradesman)->ok())->toBeTrue();
    test()->travelTo(Appointments::at('2026-11-10 10:00'));

    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = [], ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('payments', $filters), $as ?? $this->asOwner));
    $this->search = fn (string $text, ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('payments'), $as ?? $this->asOwner));
    $this->read = fn (string $id, ?Actor $as = null): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("payments/{$id}", $as ?? $this->asOwner));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('výpis ukazuje platby od nejnovější dne platby s fakturou, odběratelem, zdrojem a stornem', function () {
    $listed = ($this->list)();

    expect(($this->ids)($listed))->toBe([$this->dvorak, $this->second, $this->first])
        ->and($listed->count)->toBe(3)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->subtitle, $row->status, $row->toArray()['date']], $listed->items))->toBe([
            ['Platba 4 800 Kč', 'faktura 2026000002, Petr Dvořák, ručně zapsaná', 'active', '2026-11-09T00:00:00+01:00'],
            ['Platba 500 Kč', 'faktura 2026000001, Jan Novák, ručně zapsaná, stornovaná', 'reversed', '2026-11-08T00:00:00+01:00'],
            ['Platba 1 000 Kč', 'faktura 2026000001, Jan Novák, ručně zapsaná', 'active', '2026-11-06T00:00:00+01:00'],
        ]);
});

it('detail nese částku, den, zdroj, storno a fakturu s adresami zakázky a zákazníka', function () {
    expect(($this->read)($this->second))->toMatchArray([
        'address' => "payments/{$this->second}",
        'amount' => '500 Kč',
        'paid_on' => '2026-11-08',
        'source' => 'manual',
        'reversed' => true,
    ])->and(($this->read)($this->second)['reversed_at'])->toBe('2026-11-09T10:00:00+01:00')
        ->and(($this->read)($this->first)['invoices'])->toBe([[
            'invoice' => "invoices/{$this->novakInvoice}",
            'number' => '2026000001',
            'allocated' => '1 000 Kč',
            'job' => "jobs/{$this->novakJob}",
            'customer' => "people/{$this->novakPerson}",
        ]])
        ->and(($this->read)($this->first)['reversed'])->toBeFalse();
});

it('platba na fakturu na člověka bez zakázky nese jeho adresu jako zákazníka a najde se jeho filtrem i jménem (#1879)', function () {
    $person = People::create($this->company, 'Petr Svoboda', '+420777100300');
    PersonDocuments::move($this->company, $this->dvorakInvoice, $person);

    // Doklad bez zakázky se do dotazu na zakázky nesmí dostat jako null.
    $jobBindings = [];
    DB::listen(function ($query) use (&$jobBindings) {
        if (str_contains($query->sql, 'from "jobs"')) {
            $jobBindings = [...$jobBindings, ...$query->bindings];
        }
    });

    expect(($this->read)($this->dvorak)['invoices'])->toBe([[
        'invoice' => "invoices/{$this->dvorakInvoice}",
        'number' => '2026000002',
        'allocated' => '4 800 Kč',
        'job' => null,
        'customer' => "people/{$person}",
    ]])->and(($this->ids)(($this->list)()))->toContain($this->dvorak)
        ->and($jobBindings)->not->toContain(null)
        ->and(($this->ids)(($this->list)(['person_id' => $person])))->toBe([$this->dvorak])
        ->and(($this->ids)(($this->search)('Svoboda')))->toBe([$this->dvorak]);
});

it('filtruje stav storna, fakturu, zakázku, zákazníka a období a hledá jménem zákazníka i číslem faktury', function () {
    expect(($this->ids)(($this->list)(['state' => 'reversed'])))->toBe([$this->second])
        ->and(($this->ids)(($this->list)(['state' => 'active'])))->toBe([$this->dvorak, $this->first])
        ->and(($this->ids)(($this->list)(['document_id' => $this->dvorakInvoice])))->toBe([$this->dvorak])
        ->and(($this->ids)(($this->list)(['job_id' => $this->novakJob])))->toBe([$this->second, $this->first])
        ->and(($this->ids)(($this->list)(['person_id' => $this->novakPerson, 'state' => 'active'])))->toBe([$this->first])
        ->and(($this->ids)(($this->list)(['from' => '2026-11-08', 'to' => '2026-11-08'])))->toBe([$this->second])
        ->and(($this->ids)(($this->list)(['from' => '2026-11-08'])))->toBe([$this->dvorak, $this->second])
        ->and(($this->ids)(($this->search)('Dvořák')))->toBe([$this->dvorak])
        ->and(($this->ids)(($this->search)('novak')))->toBe([$this->second, $this->first])
        ->and(($this->search)('xyzzy')->count)->toBe(0)
        // Číslem faktury, na kterou platba šla (sdílený `DocumentFilter::matching()`, #850).
        ->and(($this->ids)(($this->search)('2026000001')))->toBe([$this->second, $this->first])
        ->and(($this->ids)(($this->search)('2026000002')))->toBe([$this->dvorak]);
});

it('platba na dvě faktury je ve výpisu jednou, v detailu má obě alokace a podtitul obě faktury', function () {
    $payment = (string) Str::uuid7();
    $third = DocumentDrafts::create($this->company, job: $this->novakJob);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($third, lumpSum: 50000))->ok())->toBeTrue();
    // Platbu na víc dokladů akce dnes nezapíše, proto přímo příkazy SQL v akci (jako `PaymentConcurrencyTest`).
    $insert = fn (string $sql, array $bindings) => expect(CompanyActions::run($this->company, new RunStatement($sql, $bindings))->ok())->toBeTrue();
    $insert("insert into payments (id, company_id, source, amount, currency, paid_on, told_by, told_at, created_at, updated_at) values (?, ?, 'manual', 30000, 'CZK', '2026-11-10', ?, now(), now(), now())", [$payment, $this->company->id, $this->owner->id]);
    foreach ([[$this->novakInvoice, 10000], [$third, 20000]] as [$document, $amount]) {
        $insert('insert into payment_allocations (id, company_id, payment_id, document_id, amount, created_at, updated_at) values (?, ?, ?, ?, ?, now(), now())', [(string) Str::uuid7(), $this->company->id, $payment, $document, $amount]);
    }

    $listed = ($this->list)(['from' => '2026-11-10']);

    expect(($this->ids)($listed))->toBe([$payment])
        ->and($listed->items[0]->subtitle)->toBe('faktura 2026000001, Jan Novák, faktura 2026000003, Jan Novák, ručně zapsaná')
        ->and(array_map(fn (array $invoice) => [$invoice['number'], $invoice['allocated']], ($this->read)($payment)['invoices']))
        ->toBe([['2026000001', '100 Kč'], ['2026000003', '200 Kč']]);
});

it('filtr document_id vrátí jen platby dané faktury a dobropis nevrátí nic', function () {
    $invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 10000)], -10000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);

    expect(($this->ids)(($this->list)(['document_id' => $this->novakInvoice])))->toBe([$this->second, $this->first])
        ->and(($this->ids)(($this->list)(['document_id' => $this->dvorakInvoice])))->toBe([$this->dvorak])
        ->and(($this->list)(['document_id' => (string) $credit->data['document_id']])->count)->toBe(0);
});

it('platba jiné firmy ani neexistující mezi platbami není', function () {
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);

    expect(($this->read)('00000000-0000-7000-8000-000000000000'))->toBeNull()
        ->and(CompanyContext::run($other->id, fn () => app(RecordKinds::class)->read("payments/{$this->first}", Actor::assistantFor($other->id, $this->owner->id))))->toBeNull()
        ->and(($this->list)()->count)->toBe(3);
});

it('člen ani Hlídač platby nečtou: výpis, hledání i čtení jsou odmítnutí s důvodem', function (string $who) {
    $member = Companies::user();
    Companies::addMember($this->company, $member, 'member');
    $as = $who === 'člen' ? Actor::assistantFor($this->company->id, $member->id) : Actor::assistant($this->company->id);

    foreach ([fn () => ($this->list)([], $as), fn () => ($this->search)('novak', $as), fn () => ($this->read)($this->first, $as)] as $refused) {
        expect($refused)->toThrow(Rejection::class, 'Záznamy druhu payments vidí jen vlastník firmy');
    }
})->with(['člen', 'Hlídač']);
