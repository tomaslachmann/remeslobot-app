<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\People;

/*
 * Druh záznamu `credit_notes` (#850): vlastník v šuplíku vidí vystavené dobropisy se zápornou částkou, fakturou, ke
 * které patří, a položkami z uloženého dokladu. Finance jen majitel (zakladatel 9. 11. 2026): člen ani Hlídač
 * dobropisy nečtou. Faktura a koncept dobropisu mezi dobropisy nejsou.
 */

uses(CleanDatabase::class);

/*
 * Firma s vlastníkem, fakturou z tabulky testů #54 (15 130 Kč) s jedním dobropisem na 100 Kč a druhou fakturou
 * druhé zakázky s dobropisem na 50 Kč. Dnes je 5. 11. 2026.
 */
beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->invoice = CreditNotes::invoice($this->company);
    $credit = CreditNotes::issue($this->company, $this->invoice, [CreditNotes::amount(1, 10000)], -10000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $this->credit = (string) $credit->data['document_id'];
    test()->travel(1)->minutes();
    $this->otherInvoice = CreditNotes::invoice($this->company);
    $second = CreditNotes::issue($this->company, $this->otherInvoice, [CreditNotes::amount(1, 5000)], -5000);
    expect($second->ok())->toBeTrue((string) $second->reason);
    $this->secondCredit = (string) $second->data['document_id'];
    $this->job = CompanyContext::run($this->company->id, fn () => DB::table('documents')->where('id', $this->credit)->value('job_id'));

    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = [], ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('credit_notes', $filters), $as ?? $this->asOwner));
    $this->search = fn (string $text, ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('credit_notes'), $as ?? $this->asOwner));
    $this->read = fn (string $id, ?Actor $as = null): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("credit_notes/{$id}", $as ?? $this->asOwner));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});

it('výpis ukazuje dobropisy od nejnovějšího s číslem, odběratelem a zápornou částkou', function () {
    $listed = ($this->list)();

    expect(($this->ids)($listed))->toBe([$this->secondCredit, $this->credit])
        ->and($listed->count)->toBe(2)
        ->and(array_map(fn (RecordRow $row) => $row->title, $listed->items))->each->toStartWith('Dobropis ')
        ->and($listed->items[1]->subtitle)->toEndWith('-100 Kč');
});

it('detail nese fakturu, ke které patří, položky, součty a důvod opravy z uloženého dokladu', function () {
    $read = ($this->read)($this->credit);

    expect($read)->toMatchArray([
        'address' => "credit_notes/{$this->credit}",
        'invoice' => "invoices/{$this->invoice}",
        'job' => "jobs/{$this->job}",
        'payable' => '-100 Kč',
        'correction_reason' => CreditNotes::REASON,
    ])
        ->and($read['totals'])->toBe(['base' => '-100 Kč', 'vat' => '0 Kč', 'total' => '-100 Kč'])
        ->and($read['lines'])->not->toBeEmpty()
        ->and($read['lines'][0])->toHaveKeys(['name', 'quantity', 'unit', 'unit_price', 'vat_rate'])
        ->and($read)->not->toHaveKeys(['payable_hellers', 'currency']);
});

it('model u položky dobropisu plátce vidí sazbu v procentech, ne v setinách procenta', function () {
    DraftRevisions::payer($this->company);
    $invoice = CreditNotes::invoice($this->company, [
        ...CreditNotes::INVOICE,
        'rates' => [['code' => 'standard', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null]],
        'lines' => array_map(fn (array $line): array => [...$line, 'vat_mode' => 'standard', 'vat_code' => 'standard'], CreditNotes::INVOICE['lines']),
    ]);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 10000)], -12100);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    $id = (string) $credit->data['document_id'];

    $line = ($this->in)(fn (RecordKinds $kinds) => $kinds->readForModel("credit_notes/{$id}", $this->asOwner))['lines'][0];

    expect($line)->toMatchArray(['vat_code' => 'standard', 'vat_rate' => '21 %'])
        ->and($line)->not->toHaveKey('vat_rate_bp');
});

it('dobropis na člověka bez zakázky nese jeho adresu jako zákazníka a najde se jeho filtrem i jménem (#1879)', function () {
    $person = People::create($this->company, 'Petr Svoboda', '+420777100300');
    PersonDocuments::move($this->company, $this->secondCredit, $person);

    expect(($this->read)($this->secondCredit))->toMatchArray(['job' => null, 'customer' => "people/{$person}"])
        ->and(($this->ids)(($this->list)()))->toContain($this->secondCredit)
        ->and(($this->ids)(($this->list)(['person_id' => $person])))->toBe([$this->secondCredit])
        ->and(($this->ids)(($this->search)('Svoboda')))->toBe([$this->secondCredit])
        // Převedený dobropis zní ve snímku vystavení pořád na Jana Nováka, a tak se najde i jeho jménem (#850).
        ->and(($this->ids)(($this->search)('novak')))->toBe([$this->secondCredit, $this->credit]);
});

it('filtruje podle zakázky a hledá jménem zákazníka; faktura, koncept dobropisu a doklad jiné firmy mezi dobropisy nejsou', function () {
    $draft = CreditNotes::draft($this->company, $this->invoice);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);

    expect(($this->ids)(($this->list)(['job_id' => $this->job])))->toBe([$this->credit])
        ->and(($this->ids)(($this->search)('novak')))->toBe([$this->secondCredit, $this->credit])
        ->and(($this->search)('xyzzy')->count)->toBe(0)
        ->and(($this->read)($this->invoice))->toBeNull()
        ->and(($this->read)($draft))->toBeNull()
        ->and(($this->list)()->count)->toBe(2)
        ->and(CompanyContext::run($other->id, fn () => app(RecordKinds::class)->read("credit_notes/{$this->credit}", Actor::assistantFor($other->id, $this->owner->id))))->toBeNull();
});

it('člen ani Hlídač dobropisy nečtou: výpis, hledání i čtení jsou odmítnutí s důvodem', function (string $who) {
    $member = Companies::user();
    Companies::addMember($this->company, $member, 'member');
    $as = $who === 'člen' ? Actor::assistantFor($this->company->id, $member->id) : Actor::assistant($this->company->id);

    foreach ([fn () => ($this->list)([], $as), fn () => ($this->search)('novak', $as), fn () => ($this->read)($this->credit, $as)] as $refused) {
        expect($refused)->toThrow(Rejection::class, 'Záznamy druhu credit_notes vidí jen vlastník firmy');
    }
})->with(['člen', 'Hlídač']);
