<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Sections\Documents\DocumentsSection;
use App\Domain\Events\EventLog;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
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
        ->and($quote->toArray()['document'])->toBe(['summary' => 'Jan Novák, 7 000 Kč', 'date' => ['kind' => 'valid_until', 'day' => '2026-12-05'], 'revision_no' => 1, 'sent_at' => '2026-11-05T10:01:00+01:00'])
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

it('shodný čas faktury a nabídky: pořadí podle ID sestupně, stránky po jednom bez duplicit a děr', function () {
    test()->travelTo(Appointments::at('2026-11-10 12:00'));
    $invoice = DocumentDrafts::create($this->company, job: DocumentDrafts::job($this->company));
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 100000))->ok())->toBeTrue();
    $quote = Quotes::create($this->company, '777222333');
    $tied = ["invoices/{$invoice}", "quotes/{$quote}"];
    usort($tied, fn (string $a, string $b) => strcmp(explode('/', $b)[1], explode('/', $a)[1]));

    $seen = [];
    $cursor = null;
    do {
        $page = ($this->list)(['limit' => 1, 'cursor' => $cursor]);
        $seen[] = $page->addresses()[0]->toString();
        $cursor = $page->nextCursor;
    } while ($cursor !== null && count($seen) < 10);

    expect($seen)->toBe([...$tied, "quotes/{$this->quote}", "invoices/{$this->invoice}"])
        ->and(($this->list)()->count)->toBe(4);
});

it('cizí firma nic nevidí: výpis i počet obou firem jsou jen jejich', function () {
    $other = Companies::create('Novák instalace');
    $otherOwner = Companies::user();
    Companies::addMember($other, $otherOwner);
    $theirInvoice = DocumentDrafts::create($other, job: DocumentDrafts::job($other));
    expect(CompanyActions::run($other, new IssueDocumentContent($theirInvoice, lumpSum: 90000))->ok())->toBeTrue();
    $theirQuote = Quotes::create($other, '777444555');
    $theirs = Actor::assistantFor($other->id, $otherOwner->id);

    $ours = ($this->list)();
    $page = CompanyContext::run($other->id, fn () => app(RecordKinds::class)->list(app(RecordKinds::class)->query('documents'), $theirs));

    expect($ours->count)->toBe(2)
        ->and(array_map(fn ($address) => $address->toString(), $ours->addresses()))->not->toContain("invoices/{$theirInvoice}", "quotes/{$theirQuote}")
        ->and($page->count)->toBe(2)
        ->and(array_map(fn ($address) => $address->toString(), $page->addresses()))->toEqualCanonicalizing(["invoices/{$theirInvoice}", "quotes/{$theirQuote}"])
        ->and(CompanyContext::run($other->id, fn () => app(DocumentsSection::class)->count($theirs)))->toBe(2);
});

it('model druh documents nedostane: list_records a search_records ho brána odmítne, get_record nic nenajde a schéma ho nenabízí', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene($this->company, '777999000', $this->owner->id);
    $uuid = (string) Str::uuid7();
    BlindFake::knows($uuid, 'ID nikdy neexistovalo: test hlídá, že druh documents model nenajde');

    $model = TradesmanTurns::ask($scene, 'Ukaž mi všechny doklady.', [
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => 'documents'], id: 'call_list'),
        Reply::withToolCall(SearchRecordsTool::NAME, ['query' => 'Novák', 'kinds' => ['documents']], id: 'call_search'),
        Reply::withToolCall(GetRecordTool::NAME, ['address' => "documents/{$uuid}"], id: 'call_get'),
        Reply::withText('Doklady z šuplíku nemám.'),
    ]);
    [$list, $search, $read] = RecordTools::results($model);
    $schema = fn (string $tool) => app(TurnTools::class)->get($tool)->definition()->parametersSchema;

    expect([$list['error'], $search['error']])->toBe([true, true])
        ->and($list['text'])->not->toContain('Faktura 2026000001')
        ->and($search['text'])->not->toContain('Faktura 2026000001')
        ->and($read['text'])->not->toContain('Faktura 2026000001')
        ->and(RecordTools::body($read['text'])['record'])->toBeNull()
        ->and([$schema(ListRecordsTool::NAME), $schema(SearchRecordsTool::NAME), $schema(GetRecordTool::NAME)])->each->not->toContain('"documents"');
});

it('čas doplacení je u poslední platné splátky, po stornu zmizí a model ho nevidí', function () {
    $actor = Actor::tradesman($this->company->id, $this->owner->id);
    $row = fn () => ($this->list)()->items[1];
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, 100000), actor: $actor)->ok())->toBeTrue();
    expect($row()->toArray()['document'])->not->toHaveKey('paid_at');
    test()->travel(3)->minutes();
    $payment = CompanyActions::run($this->company, new RecordManualPayment($this->invoice), actor: $actor);
    $recorded = ($this->in)(fn () => app(EventLog::class)->latest(PaymentRecorded::class, $payment->data['payment_id']));
    expect($payment->ok())->toBeTrue()
        ->and($row()->toArray()['document']['paid_at'])->toBe($recorded->occurredAt->setTimezone('Europe/Prague')->format(DATE_ATOM))
        ->and($row()->forModel())->not->toHaveKey('document');

    expect(CompanyActions::run($this->company, new ReversePayment($payment->data['payment_id']), actor: $actor)->ok())->toBeTrue()
        ->and($row()->toArray()['document'])->not->toHaveKey('paid_at');
});

it('dobropis po platbě neudělá ze splátky doplatek ani nezruší skutečné doplacení', function (?int $amount) {
    $invoice = CreditNotes::invoice($this->company);
    $actor = Actor::tradesman($this->company->id, $this->owner->id);
    expect(CompanyActions::run($this->company, new RecordManualPayment($invoice, $amount), actor: $actor)->ok())->toBeTrue();
    $read = fn () => collect(($this->list)()->items)->first(fn ($item) => $item->address->id === $invoice);
    $before = $read()->toArray()['document']['paid_at'] ?? null;
    expect($before !== null)->toBe($amount === null);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();
    $row = $read();
    expect($row->status)->toBe('paid')
        ->and($row->toArray()['document']['paid_at'] ?? null)->toBe($before);
})->with([[1448000], [null]]);
