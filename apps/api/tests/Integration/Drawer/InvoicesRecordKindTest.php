<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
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
 * Druh záznamu `invoices` (#52 část B2): vlastník v šuplíku vidí vystavené faktury se stavem úhrady, aby Bára
 * věděla, k čemu „Novák zaplatil“ zapsat, a kolik kdo dluží sečte kód (`amount_due`). Finance jen majitel
 * (zakladatel 9. 11. 2026): člen ani Hlídač faktury nečtou a dostanou důvod. Částky v haléřích; faktury jsou
 * vystavené 5. 11. 2026 se splatností 14 dní (19. 11.). Pomocné funkce jsou uzávěry testu, ne globální.
 */

uses(CleanDatabase::class);

/*
 * Firma s vlastníkem, dvěma fakturami Jana Nováka (2 375 Kč a 1 200 Kč) a jednou Petra Dvořáka (4 800 Kč). Novák
 * první fakturu zaplatil napůl (1 000 Kč), Dvořák celou. Dnes je 10. 11. 2026.
 */
beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->novak = DocumentDrafts::job($this->company);
    $this->novakPerson = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->novak)->value('customer_person_id'));
    $dvorak = Jobs::create($this->company, People::create($this->company, 'Petr Dvořák', '+420777888999'), 'Oprava parket');
    $this->issue = function (string $id, int $payable): string {
        expect(CompanyActions::run($this->company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();
        test()->travel(1)->minutes();

        return $id;
    };
    $this->partly = ($this->issue)(DocumentDrafts::create($this->company, job: $this->novak), 237500);
    $this->untouched = ($this->issue)(DocumentDrafts::create($this->company, job: $this->novak), 120000);
    $this->paid = ($this->issue)(DocumentDrafts::create($this->company, job: $dvorak), 480000);
    foreach ([[$this->partly, 100000], [$this->paid, null]] as [$id, $amount]) {
        expect(CompanyActions::run($this->company, new RecordManualPayment($id, $amount), actor: Actor::tradesman($this->company->id, $this->owner->id))->ok())->toBeTrue();
    }
    test()->travelTo(Appointments::at('2026-11-10 10:00'));

    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = [], ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('invoices', $filters), $as ?? $this->asOwner));
    $this->search = fn (string $text, ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('invoices'), $as ?? $this->asOwner));
    $this->read = fn (string $id, ?Actor $as = null): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("invoices/{$id}", $as ?? $this->asOwner));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('vlastník vidí faktury s odběratelem, číslem, částkou, zbytkem a stavem úhrady; přečtená faktura nese adresy zakázky, zákazníka a plateb, pečeť ne (vystavená je zapečetěná vždy)', function () {
    $listed = ($this->list)();
    $read = ($this->read)($this->partly);
    $payment = ($this->in)(fn () => DB::table('payment_allocations')->where('document_id', $this->partly)->value('payment_id'));

    expect(($this->ids)($listed))->toBe([$this->paid, $this->untouched, $this->partly])
        ->and($listed->count)->toBe(3)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->subtitle, $row->status, $row->toArray()['date']], $listed->items))->toBe([
            ['Faktura 2026000003', 'Petr Dvořák, 4 800 Kč, splatnost 2026-11-19', 'paid', '2026-11-05T10:02:00+01:00'],
            ['Faktura 2026000002', 'Jan Novák, 1 200 Kč, zbývá 1 200 Kč, splatnost 2026-11-19', 'payable', '2026-11-05T10:01:00+01:00'],
            ['Faktura 2026000001', 'Jan Novák, 2 375 Kč, zbývá 1 375 Kč, splatnost 2026-11-19', 'payable', '2026-11-05T10:00:00+01:00'],
        ])
        ->and($read)->toBe([
            'address' => "invoices/{$this->partly}",
            'number' => '2026000001',
            'type' => 'invoice',
            'buyer' => 'Jan Novák',
            'issue_date' => '2026-11-05',
            'due_date' => '2026-11-19',
            'payable' => '2 375 Kč',
            'outstanding' => '1 375 Kč',
            'billing_state' => 'payable',
            'job' => "jobs/{$this->novak}",
            'customer' => "people/{$this->novakPerson}",
            'payments' => ["payments/{$payment}"],
            'app' => ['payable_hellers' => 237500, 'outstanding_hellers' => 137500, 'currency' => 'CZK', 'vat_payer' => false],
        ]);
});

it('model dostane fakturu bez bloku pro aplikaci: částky v haléřích jsou jen pro mobil', function () {
    $forModel = ($this->in)(fn (RecordKinds $kinds) => $kinds->readForModel("invoices/{$this->partly}", $this->asOwner));

    expect($forModel)->not->toHaveKey('app')->and($forModel['number'] ?? null)->toBe('2026000001');
});

it('faktura na člověka bez zakázky nese jeho adresu jako zákazníka a najde se jeho filtrem i jménem, i jménem odběratele ze snímku (#1879, #850)', function () {
    $person = People::create($this->company, 'Petr Svoboda', '+420777100300');
    PersonDocuments::move($this->company, $this->untouched, $person);

    expect(($this->read)($this->untouched))->toMatchArray(['number' => '2026000002', 'billing_state' => 'payable', 'job' => null, 'customer' => "people/{$person}"])
        ->and(($this->ids)(($this->list)()))->toContain($this->untouched)
        ->and(($this->ids)(($this->list)(['person_id' => $person])))->toBe([$this->untouched])
        ->and(($this->ids)(($this->list)(['person_id' => $this->novakPerson])))->toBe([$this->partly])
        ->and(($this->ids)(($this->search)('Svoboda')))->toBe([$this->untouched])
        // Faktura převedená na Svobodu zní ve snímku vystavení pořád na Jana Nováka, a tak se najde i jeho jménem (#850).
        ->and(($this->ids)(($this->search)('novak')))->toBe([$this->untouched, $this->partly])
        ->and(($this->read)($this->untouched)['buyer'] ?? null)->toBe('Jan Novák');
});

it('faktura na jiného člověka bez zakázky se ve výpisu podle person_id neobjeví (#1879)', function () {
    $person = People::create($this->company, 'Petr Svoboda', '+420777100300');
    $stranger = People::create($this->company, 'Eva Cizí', '+420777100399');
    PersonDocuments::move($this->company, $this->untouched, $person);
    PersonDocuments::move($this->company, $this->paid, $stranger);

    expect(($this->ids)(($this->list)(['person_id' => $person])))->toBe([$this->untouched])
        ->and(($this->ids)(($this->list)(['person_id' => $stranger])))->toBe([$this->paid]);
});

it('výpis řadí podle vystavení, ne podle vzniku konceptu', function () {
    $older = DocumentDrafts::create($this->company, job: $this->novak);
    test()->travel(1)->minutes();
    $newer = ($this->issue)(DocumentDrafts::create($this->company, job: $this->novak), 10000);
    ($this->issue)($older, 10000);

    expect(array_slice(($this->ids)(($this->list)()), 0, 2))->toBe([$older, $newer]);
});

it('filtruje stav úhrady, zakázku a zákazníka a hledá jménem zákazníka', function () {
    expect(($this->ids)(($this->list)(['billing_state' => 'payable'])))->toBe([$this->untouched, $this->partly])
        ->and(($this->ids)(($this->list)(['billing_state' => 'paid'])))->toBe([$this->paid])
        ->and(($this->list)(['billing_state' => 'overdue'])->count)->toBe(0)
        ->and(($this->ids)(($this->list)(['job_id' => $this->novak])))->toBe([$this->untouched, $this->partly])
        ->and(($this->ids)(($this->list)(['person_id' => $this->novakPerson])))->toBe([$this->untouched, $this->partly])
        ->and(($this->list)(['person_id' => $this->novakPerson, 'billing_state' => 'paid'])->count)->toBe(0)
        ->and(($this->ids)(($this->search)('novak')))->toBe([$this->untouched, $this->partly])
        ->and(($this->ids)(($this->search)('Dvořák')))->toBe([$this->paid])
        ->and(($this->search)('xyzzy')->count)->toBe(0);
});

it('po splatnosti je faktura až den po dni splatnosti v pásmu firmy; zaplacená zůstává zaplacená', function (string $at, string $state) {
    test()->travelTo(Appointments::at($at));

    expect(($this->ids)(($this->list)(['billing_state' => $state])))->toBe([$this->untouched, $this->partly])
        ->and(($this->read)($this->partly)['billing_state'] ?? null)->toBe($state)
        ->and(($this->read)($this->paid)['billing_state'] ?? null)->toBe('paid');
})->with([
    'den splatnosti večer' => ['2026-11-19 23:30', 'payable'],
    'půl hodiny po půlnoci (v UTC ještě 19. 11.)' => ['2026-11-20 00:30', 'overdue'],
]);

it('kolik kdo dluží sečte kód mírou amount_due ze zbytků faktur', function () {
    $total = fn (array $filters) => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', $filters, $this->asOwner));

    expect($total(['person_id' => $this->novakPerson]))->toMatchObject(['value' => 257500, 'count' => 2])
        ->and($total([]))->toMatchObject(['value' => 257500, 'count' => 3])
        ->and($total(['billing_state' => 'paid']))->toMatchObject(['value' => 0, 'count' => 1]);
});

it('koncept, dobropis ani faktura jiné firmy mezi fakturami nejsou; dobropis sníží zbytek faktury jednou, i v amount_due', function () {
    $draft = DocumentDrafts::create($this->company, job: $this->novak);
    $credit = CreditNotes::issue($this->company, $this->partly, [CreditNotes::amount(1, 10000)], -10000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $creditNote = (string) $credit->data['document_id'];
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    $foreign = DocumentDrafts::create($other);
    CompanyActions::run($other, new IssueDocumentContent($foreign, lumpSum: 10000));

    expect(($this->ids)(($this->list)()))->toBe([$this->paid, $this->untouched, $this->partly])
        ->and(($this->read)($draft))->toBeNull()
        ->and(($this->read)($creditNote))->toBeNull()
        ->and(($this->read)($this->partly)['outstanding'] ?? null)->toBe('1 275 Kč')
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', ['person_id' => $this->novakPerson], $this->asOwner)))->toMatchObject(['value' => 247500, 'count' => 2])
        ->and(($this->read)($foreign))->toBeNull()
        ->and(CompanyContext::run($other->id, fn () => app(RecordKinds::class)->read("invoices/{$foreign}", Actor::assistantFor($other->id, $this->owner->id))))->not->toBeNull();
});

it('člen ani Hlídač faktury nečtou: výpis, hledání, čtení i součet jsou odmítnutí s důvodem', function (string $who) {
    $member = Companies::user();
    Companies::addMember($this->company, $member, 'member');
    $as = $who === 'člen' ? Actor::assistantFor($this->company->id, $member->id) : Actor::assistant($this->company->id);
    $refusals = [
        fn () => ($this->list)([], $as),
        fn () => ($this->list)(['billing_state' => 'payable'], $as),
        fn () => ($this->search)('novak', $as),
        fn () => ($this->read)($this->partly, $as),
    ];

    foreach ($refusals as $refused) {
        expect($refused)->toThrow(Rejection::class, 'Záznamy druhu invoices vidí jen vlastník firmy');
    }
    expect(fn () => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', [], $as)))->toThrow(Rejection::class, 'Finance vidí jen vlastník')
        ->and(($this->list)()->count)->toBe(3);
})->with(['člen', 'Hlídač']);

it('faktura se najde celým číslem dokladu, i číslem, které má faktura jiné firmy, jen ve své firmě; neúplné číslo nic nenajde; platba se najde číslem své faktury', function () {
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    $foreign = DocumentDrafts::create($other);
    expect(CompanyActions::run($other, new IssueDocumentContent($foreign, lumpSum: 10000))->ok())->toBeTrue();
    $payment = ($this->in)(fn () => DB::table('payment_allocations')->where('document_id', $this->partly)->value('payment_id'));

    expect(($this->ids)(($this->search)('2026000002')))->toBe([$this->untouched])
        ->and(($this->ids)(($this->search)('2026000001')))->toBe([$this->partly])
        ->and(($this->search)('000002')->count)->toBe(0)
        ->and(($this->search)('2026000009')->count)->toBe(0)
        ->and(($this->ids)(($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('2026000001'), $kinds->query('invoices', ['billing_state' => 'paid']), $this->asOwner))))->toBe([])
        // Platba se najde číslem faktury, na kterou šla: pravidlo je sdílené (`DocumentFilter::matching()`).
        ->and(($this->ids)(($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('2026000001'), $kinds->query('payments'), $this->asOwner))))->toBe([$payment])
        ->and(($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('2026000002'), $kinds->query('payments'), $this->asOwner))->count)->toBe(0);
});

it('číslo nad rozsah pořadí dokladu (telefon, účet, překlep) nic nenajde a hledání nespadne, ani napříč druhy (review #2092 B1)', function () {
    expect(($this->search)('+420777123456')->count)->toBe(0)
        ->and(($this->search)('2900123456')->count)->toBe(0)
        ->and(($this->search)('1234567890123456789012345')->count)->toBe(0)
        ->and(($this->in)(fn (RecordKinds $kinds) => array_sum(array_map(fn (string $kind): int => $kinds->search(new TextQuery('+420777123456'), $kinds->query($kind), $this->asOwner)->count, $kinds->names()))))->toBe(0);
});

it('filtruje období vystavení a splatnosti, i v součtu amount_due', function () {
    test()->travelTo(Appointments::at('2026-12-01 10:00'));
    $december = ($this->issue)(DocumentDrafts::create($this->company, job: $this->novak), 50000);
    test()->travelTo(Appointments::at('2026-12-02 10:00'));
    $total = fn (array $filters) => ($this->in)(fn (RecordKinds $kinds) => $kinds->total('invoices', 'amount_due', $filters, $this->asOwner));

    expect(($this->ids)(($this->list)(['from' => '2026-11-06'])))->toBe([$december])
        ->and(($this->ids)(($this->list)(['to' => '2026-11-05'])))->toBe([$this->paid, $this->untouched, $this->partly])
        ->and(($this->ids)(($this->list)(['from' => '2026-11-05', 'to' => '2026-11-05'])))->toBe([$this->paid, $this->untouched, $this->partly])
        ->and(($this->ids)(($this->list)(['due_from' => '2026-11-20'])))->toBe([$december])
        ->and(($this->ids)(($this->list)(['due_to' => '2026-11-19'])))->toBe([$this->paid, $this->untouched, $this->partly])
        ->and(($this->list)(['due_from' => '2026-11-20', 'due_to' => '2026-12-14'])->count)->toBe(0)
        ->and(($this->ids)(($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('Novák'), $kinds->query('invoices', ['from' => '2026-12-01']), $this->asOwner))))->toBe([$december])
        ->and($total(['person_id' => $this->novakPerson, 'from' => '2026-12-01']))->toMatchObject(['value' => 50000, 'count' => 1])
        ->and($total(['person_id' => $this->novakPerson, 'due_to' => '2026-11-19']))->toMatchObject(['value' => 257500, 'count' => 2]);
});

it('faktury se sčítají a spolu s náklady, platbami a dobropisy nesou peníze, proto tah, který je přečetl, jde přes kontrolu částek (#850)', function () {
    expect(app(RecordKinds::class)->measured('invoices'))->toBeTrue()
        ->and(app(RecordKinds::class)->measured('people'))->toBeFalse()
        ->and(app(RecordKinds::class)->measured('neznamy'))->toBeFalse()
        ->and(array_map(fn (string $kind) => app(RecordKinds::class)->carriesMoney($kind), ['invoices', 'costs', 'payments', 'credit_notes', 'quotes', 'price_list', 'people', 'neznamy']))->toBe([true, true, true, true, true, false, false, false]);
});
