<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Context\Dossier\Subjects\Job\JobDossier;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Otevřené doklady ve složce zakázky, člověka a firmy (#1517, story #1516): Bára ví, co je k úhradě a po splatnosti, kolik
 * zbývá, co a kdy řemeslník řekl, že přišlo, a kolik připomínek odešlo; přeplatek po dobropisu je fakt. Stav a částky
 * jsou z `DocumentBilling::balances()`, ve tvaru k vyslovení, ne v haléřích (#2059). Faktury jsou vystavené 5. 11. 2026 se splatností 19. 11.
 *
 * | Situace | Ve složce |
 * |---|---|
 * | faktura k úhradě, splatnost za 5 dní | doklad, stav k úhradě |
 * | faktura po splatnosti 3 dny, zaplaceno 5 000 z 12 400 | doklad, po splatnosti, zbývá 7 400, platba 5 000 „řekl jsi“ |
 * | faktura s jednou odeslanou připomínkou | doklad + připomínka s datem |
 * | faktura plně dobropisovaná | nic |
 * | zaplaceno a pak dobropis 2 000 | „přeplatek 2 000“ (`overpaid`) ve složce zakázky, ne u člověka ani na poradě (#1524) |
 * | 5 000 z 12 400 a dobropis 1 000 | k úhradě, zbývá 6 400, bez přeplatku |
 * | další platba 6 000 a druhý dobropis 1 000 | přeplatek 600 (víc plateb i dobropisů) |
 * | storno platby po dobropisu | zase k úhradě, bez přeplatku |
 * | přeplatek 15 dní po dobropisu | nic (okno složky, nic se neeviduje) |
 * | přeplatek faktury na kontakt bez zakázky | jen na poradě (složka firmy) |
 * | koncept | nic |
 * | člověk (místnost) | doklady jeho zakázek i doklad na něj bez zakázky (#1879) |
 * | doklad jiné firmy | nikdy |
 * | plátce, daň v částce | `payable` „… s DPH“, `outstanding` bez věty o dani |
 * | smíšená daň (v částce i přenesená) | `payable` chybí, `outstanding` je |
 * | faktura na 1 200 Kč po splatnosti | „1 200 Kč“, žádný klíč `*_hellers` ve složce zakázky, člověka ani firmy (#2059) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->job = DocumentDrafts::job($this->company);
});

/** Vystavená faktura na `$payable` haléřů u zakázky `$job` firmy `$company`; vrátí její ID. */
function dossierDocumentIssued(mixed $company, string $job, int $payable): string
{
    $id = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();
    test()->travel(1)->minutes();

    return $id;
}

/** Ruční platba vlastníka k dokladu; `null` = celý zbytek. */
function dossierDocumentPaid(mixed $company, string $owner, string $document, ?int $amount = null): void
{
    expect(CompanyActions::run($company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($company->id, $owner))->ok())->toBeTrue();
}

/**
 * Otevřené doklady ve složce subjektu v okamžiku `$at` (čas firmy).
 *
 * @return list<array<string, mixed>>|null
 */
function dossierDocuments(mixed $company, string $type, string $id, string $at): ?array
{
    return Dossiers::of($company, $type, $id, Appointments::at($at))['open_items'][DocumentItems::NAME] ?? null;
}

it('faktura k úhradě se splatností za 5 dní je ve složce zakázky i firmy se stavem k úhradě', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);

    $item = [
        'document_id' => $invoice,
        'number' => '2026000001',
        'type' => 'invoice',
        'job_id' => $this->job,
        'buyer' => 'Jan Novák',
        'issue_date' => '2026-11-05',
        'due_date' => '2026-11-19',
        'payable' => '12 400 Kč',
        'outstanding' => '12 400 Kč',
        'billing_state' => 'payable',
    ];
    expect(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00'))->toBe([$item])
        ->and(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00'))->toBe([$item]);
});

it('faktura na 1 200 Kč po splatnosti: složka říká „1 200 Kč“ a nikde nedá holé haléře (#2059)', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 120000);
    dossierDocumentPaid($this->company, $this->owner->id, $invoice, 20000);
    $hellerKeys = function (array $dossier): array {
        $keys = [];
        array_walk_recursive($dossier, function (mixed $value, int|string $key) use (&$keys) {
            if (is_string($key) && str_ends_with($key, '_hellers')) {
                $keys[] = $key;
            }
        });

        return $keys;
    };
    $at = Appointments::at('2026-11-22 08:00');

    expect(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-22 08:00')[0] ?? [])
        ->toMatchArray(['document_id' => $invoice, 'payable' => '1 200 Kč', 'outstanding' => '1 000 Kč', 'billing_state' => 'overdue'])
        ->and($hellerKeys(Dossiers::of($this->company, CueSubject::JOB, $this->job, $at)))->toBe([])
        ->and($hellerKeys(Dossiers::of($this->company, CueSubject::ROOM, CreditNotes::room($this->company, $invoice), $at)))->toBe([])
        ->and($hellerKeys(Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id, $at)))->toBe([]);
});

/** Vystavená faktura s položkami `$lines` (základní sazba 21 %) u zakázky `$job`; vrátí její ID. */
function dossierVatDocumentIssued(mixed $company, string $job, LineItem ...$lines): string
{
    $date = LocalDate::fromString('2026-11-05');
    $rates = new VatRateSchedule([['code' => 'standard', 'rate_bp' => 2100, 'valid_from' => '2013-01-01', 'valid_until' => null]]);
    $rows = array_map(fn (LineItem $line): array => [
        'name' => 'Pokládka vinylu', 'quantity' => $line->quantity, 'unit' => 'square_metre', 'unit_price' => $line->unitPrice,
        'vat_code' => $line->vatCode, 'vat_mode' => $line->vatMode, 'vat_rate_bp' => $line->vatCode === null ? 0 : 2100, 'origin' => 'said', 'price_list_item_id' => null,
    ], $lines);
    $content = new DocumentContent($rows, DocumentTotals::compute($lines, 'net', $date, PaymentMethod::Cash, $rates), 'net', $date, new PaymentTerms(PaymentMethod::Cash));
    $id = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($id, content: $content))->ok())->toBeTrue();
    test()->travel(1)->minutes();

    return $id;
}

it('plátce: k úhradě „s DPH“, zbytek bez věty o dani; u smíšené daně částka k úhradě chybí a zbytek zůstane (#2059)', function () {
    // Přenesená daň chce DIČ zákazníka na dokladu.
    $person = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->job)->value('customer_person_id'));
    DB::connection(Connections::OWNER)->table('persons')->where('id', $person)->update(['dic' => 'CZ27074358']);
    dossierVatDocumentIssued($this->company, $this->job, new LineItem('1.000', 100000, 'standard', 'standard'));
    $mixedId = dossierVatDocumentIssued($this->company, $this->job, new LineItem('1.000', 100000, 'standard', 'standard'), new LineItem('1.000', 50000, 'reverse_charge_92e', null));
    // Detail faktury v Šuplíku má stejné pravidlo: bez pravdivé věty o dani pole k úhradě chybí, není null.
    $drawer = CompanyContext::run($this->company->id, fn () => app(RecordKinds::class)->read("invoices/{$mixedId}", Actor::assistantFor($this->company->id, $this->owner->id)));

    [$payer, $mixed] = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00') ?? [[], []];

    expect($payer)->toMatchArray(['payable' => '1 210 Kč s DPH', 'outstanding' => '1 210 Kč'])
        ->and($mixed)->toMatchArray(['outstanding' => '1 710 Kč'])->not->toHaveKey('payable')
        ->and($drawer)->toMatchArray(['outstanding' => '1 710 Kč'])->not->toHaveKey('payable');
});

it('po splatnosti 3 dny s částečnou platbou: zbývá 7 400, dní po splatnosti a platba „řekl jsi“ s časem; po splatnosti podle dne firmy', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    test()->travelTo(Appointments::at('2026-11-10 09:14'));
    dossierDocumentPaid($this->company, $this->owner->id, $invoice, 500000);

    $item = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-22 08:00')[0] ?? [];

    expect($item)->toMatchArray(['billing_state' => 'overdue', 'outstanding' => '7 400 Kč', 'payable' => '12 400 Kč', 'days_overdue' => 3])
        ->and($item['payments'] ?? null)->toBe([[
            'amount' => '5 000 Kč',
            'paid_on' => '2026-11-10',
            'source' => 'manual',
            'told_at' => '2026-11-10T09:14:00+01:00',
        ]])
        ->and($item)->not->toHaveKey('reminders_sent')
        ->and(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-19 23:30')[0] ?? [])->toMatchArray(['billing_state' => 'payable'])->not->toHaveKey('days_overdue')
        // Půl hodiny po půlnoci v Praze je v UTC ještě den splatnosti; po splatnosti je podle dne firmy.
        ->and(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-20 00:30')[0] ?? [])->toMatchArray(['billing_state' => 'overdue', 'days_overdue' => 1]);
});

it('odeslaná připomínka k dokladu je u něj s dnem a šablonou; stažená ani zpráva šablonou připomínky bez klíče dokladu ne', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    $room = CreditNotes::room($this->company, $invoice);
    $reminder = CompanyContext::run($this->company->id, fn () => app(MessageTemplates::class)->render(InvoiceReminderTemplate::NAME, RemindableInvoice::claim(RemindableInvoice::find($invoice), LocalDate::fromString('2026-11-05'))));
    $send = fn (string $key) => Outbound::queued($this->company, Outbound::send($this->company, $room, $reminder, InitiatedBy::Assistant, key: $key));
    $sent = $send(ReminderMessageKey::of('test:sent', $invoice));
    Dossiers::patchMessage($sent->id, ['status' => 'sent', 'local_date' => '2026-11-20']);
    Dossiers::patchMessage($send(ReminderMessageKey::of('test:withdrawn', $invoice))->id, ['status' => 'withdrawn']);
    Dossiers::patchMessage($send('test:other')->id, ['status' => 'sent']);

    $item = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-22 08:00')[0] ?? [];

    expect($item['reminders_sent'] ?? null)->toBe([[
        'message_id' => $sent->id,
        'template' => InvoiceReminderTemplate::NAME,
        'channel' => $sent->channel,
        'status' => 'sent',
        'sent_on' => '2026-11-20',
    ]]);
});

it('plně dobropisovaná faktura, koncept ani dobropis ve složce nejsou', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    $credit = CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 1240000)], -1240000);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
    DocumentDrafts::create($this->company, job: $this->job);

    // I v okně složky po dobropisu (#1524): nulový zbytek není přeplatek.
    expect(Dossiers::of($this->company, CueSubject::JOB, $this->job, Appointments::at('2026-11-14 08:00'))['open_items'])->not->toHaveKey(DocumentItems::NAME)
        ->and(Dossiers::of($this->company, CueSubject::JOB, $this->job, Appointments::at('2026-11-22 08:00'))['open_items'])->not->toHaveKey(DocumentItems::NAME)
        ->and(Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id, Appointments::at('2026-11-22 08:00'))['open_items'])->not->toHaveKey(DocumentItems::NAME);
});

it('zaplaceno a pak dobropis 2 000: přeplatek je ve složce zakázky s dluhem zákazníkovi k vyslovení, u člověka ani na poradě ne (#1524)', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $invoice);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();
    $room = CreditNotes::room($this->company, $invoice);

    $item = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00')[0] ?? [];

    expect($item)->toMatchArray(['document_id' => $invoice, 'billing_state' => 'paid', 'overpaid' => '2 000 Kč'])
        ->not->toHaveKey('outstanding')
        ->not->toHaveKey('days_overdue')
        ->and($item['payments'] ?? [])->toHaveCount(1)
        ->and(dossierDocuments($this->company, CueSubject::ROOM, $room, '2026-11-14 08:00'))->toBeNull()
        ->and(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00'))->toBeNull();
});

it('částečná úhrada s dobropisem přeplatek nemá; víc plateb a dobropisů ho sečte; storno platby ho zruší (#1524)', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    $tradesman = Actor::tradesman($this->company->id, $this->owner->id);
    $at = fn () => dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00')[0] ?? [];
    dossierDocumentPaid($this->company, $this->owner->id, $invoice, 500000);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 100000)], -100000)->ok())->toBeTrue();
    $partial = $at();
    $second = CompanyActions::run($this->company, new RecordManualPayment($invoice, 600000), actor: $tradesman);
    expect($second->ok())->toBeTrue()
        ->and(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 100000)], -100000)->ok())->toBeTrue();
    $overpaid = $at();
    expect(CompanyActions::run($this->company, new ReversePayment($second->data['payment_id']), actor: $tradesman)->ok())->toBeTrue();

    expect($partial)->toMatchArray(['billing_state' => 'payable', 'outstanding' => '6 400 Kč'])->not->toHaveKey('overpaid')
        ->and($overpaid)->toMatchArray(['billing_state' => 'paid', 'overpaid' => '600 Kč'])->not->toHaveKey('outstanding')
        ->and($overpaid['payments'] ?? [])->toHaveCount(2)
        ->and($at())->toMatchArray(['billing_state' => 'payable', 'outstanding' => '5 400 Kč'])->not->toHaveKey('overpaid');
});

it('přeplatek je ve složce jen v okně složky od posledního dobropisu; nic se neuložilo, po okně zmizí (#1524)', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $invoice);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 100000)], -100000)->ok())->toBeTrue();
    test()->travelTo(Appointments::at('2026-11-10 10:00'));
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 50000)], -50000)->ok())->toBeTrue();

    // Druhý dobropis 10. 11. 10:00: okno 14 dní běží od něj, ne od prvního.
    expect(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-24 10:00')[0] ?? [])->toMatchArray(['overpaid' => '1 500 Kč'])
        ->and(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-24 10:01'))->toBeNull();
});

it('přeplatek faktury na kontakt bez zakázky je jen na poradě, ne ve složce člověka (#1524)', function () {
    $onJob = dossierDocumentIssued($this->company, $this->job, 300000);
    $room = CreditNotes::room($this->company, $onJob);
    $person = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->job)->value('customer_person_id'));
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $invoice);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();
    PersonDocuments::move($this->company, $invoice, $person);

    $company = dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00') ?? [];

    expect(array_column($company, 'document_id'))->toBe([$onJob, $invoice])
        ->and($company[1] ?? [])->toMatchArray(['job_id' => null, 'overpaid' => '2 000 Kč'])
        ->and(array_column(dossierDocuments($this->company, CueSubject::ROOM, $room, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$onJob]);
});

it('uhrazená faktura bez přeplatku ve složce není, ani u zakázky, ani u člověka (místnost)', function () {
    $paid = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $paid);
    $open = dossierDocumentIssued($this->company, $this->job, 300000);
    $room = CreditNotes::room($this->company, $open);

    expect(array_column(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$open])
        ->and(array_column(dossierDocuments($this->company, CueSubject::ROOM, $room, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$open]);
});

it('u člověka (místnost) jsou doklady jeho zakázek i doklad na něj bez zakázky; ve složce zakázky ten bez zakázky není (#1879)', function () {
    $onJob = dossierDocumentIssued($this->company, $this->job, 1240000);
    $room = CreditNotes::room($this->company, $onJob);
    $person = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', $this->job)->value('customer_person_id'));
    $own = dossierDocumentIssued($this->company, $this->job, 300000);
    PersonDocuments::move($this->company, $own, $person);
    $stranger = dossierDocumentIssued($this->company, DocumentDrafts::job($this->company), 50000);

    expect(array_column(dossierDocuments($this->company, CueSubject::ROOM, $room, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$onJob, $own])
        ->and(array_column(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$onJob])
        ->and(array_column(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$onJob, $own, $stranger]);
});

it('doklad jiné firmy není nikdy ve složce zakázky ani firmy', function () {
    $mine = dossierDocumentIssued($this->company, $this->job, 1240000);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    // Doklady po splatnosti má porada, jen když je jejich hlídání zapnuté (#2540).
    Rules::activity($this->company, true, 'overdue_invoices');
    Rules::activity($other, true, 'overdue_invoices');
    $otherJob = DocumentDrafts::job($other);
    $foreign = dossierDocumentIssued($other, $otherJob, 990000);

    expect(array_column(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-22 08:00') ?? [], 'document_id'))->toBe([$mine])
        ->and(array_column(dossierDocuments($other, CueSubject::COMPANY, $other->id, '2026-11-22 08:00') ?? [], 'document_id'))->toBe([$foreign])
        ->and(fn () => dossierDocuments($this->company, CueSubject::JOB, $otherJob, '2026-11-22 08:00'))->toThrow(ModelNotFoundException::class);
});

it('složka zakázky nevezme doklad jiné zakázky téže firmy, složka firmy ano', function () {
    $mine = dossierDocumentIssued($this->company, $this->job, 1240000);
    $otherJob = DocumentDrafts::job($this->company);
    $other = dossierDocumentIssued($this->company, $otherJob, 300000);

    expect(array_column(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$mine])
        ->and(array_column(dossierDocuments($this->company, CueSubject::JOB, $otherJob, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$other])
        ->and(array_column(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$mine, $other]);
});

it('napřed otevřené doklady, pak přeplatky; nad limit jen počet těch, které se nevešly', function () {
    $overpaid = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $overpaid);
    expect(CreditNotes::issue($this->company, $overpaid, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();
    $first = dossierDocumentIssued($this->company, $this->job, 100000);
    $second = dossierDocumentIssued($this->company, $this->job, 200000);
    $focus = CompanyContext::run($this->company->id, fn () => app(JobDossier::class)->focus($this->job));
    $of = fn (int $limit) => CompanyContext::run($this->company->id, fn () => app(DocumentItems::class)->of($focus, CarbonImmutable::parse('2026-11-14 08:00', 'Europe/Prague'), $limit));

    $limited = $of(2);
    $all = $of(20);

    expect(array_column($limited, 'document_id'))->toBe([$first, $second])
        ->and($limited[0])->not->toHaveKey(DocumentItems::NOT_SHOWN)
        ->and($limited[1][DocumentItems::NOT_SHOWN] ?? null)->toBe(1)
        ->and(array_column($all, 'document_id'))->toBe([$first, $second, $overpaid])
        ->and(array_filter($all, fn (array $item) => isset($item[DocumentItems::NOT_SHOWN])))->toBe([]);
});
