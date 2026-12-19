<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Sections\Documents\DocumentsSection;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Quotes;

/*
 * Druh záznamu `documents` (#2066): pohled „Vše“ v přihrádce Doklady, vystavené faktury a nabídky jedním výpisem od
 * nejnovějšího. Řádek je řádek druhu faktury nebo nabídky, aplikace v něm dostane větu bez data a datum zvlášť, Bára
 * (podtitulek s ISO datem) nic navíc. Druh je jen pro aplikaci a finance čte jen vlastník. Dnes je 10. 11. 2026.
 */

uses(CleanDatabase::class);

/*
 * Firma s vlastníkem, fakturou (vystavená 5. 11., splatná 19. 11.), nabídkou (odeslaná o minutu později) a konceptem
 * faktury, který mezi doklady není.
 */
beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $job = DocumentDrafts::job($this->company);
    $this->invoice = DocumentDrafts::create($this->company, job: $job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($this->invoice, lumpSum: 237500))->ok())->toBeTrue();
    DocumentDrafts::create($this->company, job: $job);
    test()->travel(1)->minutes();
    $this->quote = Quotes::create($this->company, '777111111');
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    test()->travelTo(Appointments::at('2026-11-10 10:00'));

    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $query = [], ?Actor $as = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('documents', limit: $query['limit'] ?? 20, cursor: $query['cursor'] ?? null), $as ?? $this->asOwner));
});

it('výpis spojí faktury a nabídky od nejnovějšího a řádky nesou adresy svých druhů', function () {
    $listed = ($this->list)();

    expect($listed->count)->toBe(2)
        ->and(array_map(fn (RecordRow $row) => [$row->address->toString(), $row->title, $row->status], $listed->items))->toBe([
            ["quotes/{$this->quote}", 'Nabídka: Koupelna Nováková', 'sent'],
            ["invoices/{$this->invoice}", 'Faktura 2026000001', 'payable'],
        ]);
});

it('stránkuje: kurzor vede na další doklad a na posledním je prázdný', function () {
    $first = ($this->list)(['limit' => 1]);
    $second = ($this->list)(['limit' => 1, 'cursor' => $first->nextCursor]);

    expect($first->addresses()[0]->toString())->toBe("quotes/{$this->quote}")
        ->and($first->count)->toBe(2)
        ->and($second->addresses()[0]->toString())->toBe("invoices/{$this->invoice}")
        ->and($second->nextCursor)->toBeNull();
});

it('aplikace dostane větu bez data a datum zvlášť, Bára podtitulek s datem a nic navíc', function () {
    [$quote, $invoice] = ($this->list)()->items;

    expect($invoice->subtitle)->toBe('Jan Novák, 2 375 Kč, zbývá 2 375 Kč, splatnost 2026-11-19')
        ->and($invoice->toArray()['document'])->toBe(['summary' => 'Jan Novák, 2 375 Kč, zbývá 2 375 Kč', 'date' => ['kind' => 'due', 'day' => '2026-11-19']])
        ->and($invoice->forModel())->not->toHaveKey('document')
        ->and($quote->subtitle)->toBe('Jan Novák, 7 000 Kč, platí do 2026-12-05')
        ->and($quote->toArray()['document'])->toBe(['summary' => 'Jan Novák, 7 000 Kč', 'date' => ['kind' => 'valid_until', 'day' => '2026-12-05']])
        ->and($quote->forModel())->not->toHaveKey('document');
});

it('druh vidí jen aplikace: ve výčtu druhů pro model není, ale registr ho zná', function () {
    $kinds = app(RecordKinds::class);

    expect($kinds->names())->not->toContain('documents')
        ->and(array_map(fn ($kind) => $kind->name(), $kinds->all()))->not->toContain('documents')
        ->and($kinds->find('documents'))->not->toBeNull();
});

it('člen ani Hlídač doklady nečtou a dlaždice přihrádky pro ně nemá údaj; vlastníkovi ukáže počet', function (string $who) {
    $member = Companies::user();
    Companies::addMember($this->company, $member, 'member');
    $as = $who === 'člen' ? Actor::assistantFor($this->company->id, $member->id) : Actor::assistant($this->company->id);

    expect(fn () => ($this->list)([], $as))->toThrow(Rejection::class, 'Záznamy druhu documents vidí jen vlastník firmy')
        ->and(CompanyContext::run($this->company->id, fn () => app(DocumentsSection::class)->count($as)))->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => app(DocumentsSection::class)->count($this->asOwner)))->toBe(2);
})->with(['člen', 'Hlídač']);
