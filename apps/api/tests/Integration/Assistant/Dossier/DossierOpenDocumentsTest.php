<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentReminders;
use App\Domain\Assistant\Context\Dossier\Subjects\Job\JobDossier;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Outbound;
use Tests\Support\Outbound\InvoiceReminderTemplate;

/*
 * Otevřené doklady ve složce zakázky a firmy (#1517, story #1516): Bára ví, co je k úhradě a po splatnosti, kolik
 * zbývá, co a kdy řemeslník řekl, že přišlo, a kolik připomínek odešlo; přeplatek po dobropisu je fakt. Stav a částky
 * jsou z `DocumentBilling::balances()`, v haléřích. Faktury jsou vystavené 5. 11. 2026 se splatností 19. 11.
 *
 * | Situace | Ve složce |
 * |---|---|
 * | faktura k úhradě, splatnost za 5 dní | doklad, stav k úhradě |
 * | faktura po splatnosti 3 dny, zaplaceno 5 000 z 12 400 | doklad, po splatnosti, zbývá 7 400, platba 5 000 „řekl jsi“ |
 * | faktura s jednou odeslanou připomínkou | doklad + připomínka s datem |
 * | faktura plně dobropisovaná | nic |
 * | zaplaceno a pak dobropis 2 000 | „přeplatek 2 000“ |
 * | koncept | nic |
 * | doklad jiné firmy | nikdy |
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
        'payable_hellers' => 1240000,
        'outstanding_hellers' => 1240000,
        'currency' => 'CZK',
        'billing_state' => 'payable',
    ];
    expect(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00'))->toBe([$item])
        ->and(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-14 08:00'))->toBe([$item]);
});

it('po splatnosti 3 dny s částečnou platbou: zbývá 7 400, dní po splatnosti a platba „řekl jsi“ s kým a kdy', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    test()->travelTo(Appointments::at('2026-11-10 09:14'));
    dossierDocumentPaid($this->company, $this->owner->id, $invoice, 500000);

    $item = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-22 08:00')[0] ?? [];

    expect($item)->toMatchArray(['billing_state' => 'overdue', 'outstanding_hellers' => 740000, 'payable_hellers' => 1240000, 'days_overdue' => 3])
        ->and($item['payments'] ?? null)->toBe([[
            'amount_hellers' => 500000,
            'paid_on' => '2026-11-10',
            'source' => 'manual',
            'told_by' => $this->owner->id,
            'told_at' => '2026-11-10T09:14:00+01:00',
        ]])
        ->and($item)->not->toHaveKey('reminders_sent')
        ->and(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-19 23:30')[0] ?? [])->toMatchArray(['billing_state' => 'payable'])->not->toHaveKey('days_overdue');
});

it('odeslaná připomínka k dokladu je u něj s dnem a šablonou; stažená zpráva ani zpráva bez tvrzení dokladu ne', function () {
    app()->tag([InvoiceReminderTemplate::class], RoomsServiceProvider::TEMPLATES);
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    $room = CreditNotes::room($this->company, $invoice);
    $claims = json_encode([['kind' => DocumentReminders::CLAIM_KIND, 'document_id' => strtolower($invoice)]], JSON_THROW_ON_ERROR);
    $send = fn () => Outbound::queued($this->company, Outbound::send($this->company, $room, new InvoiceReminderTemplate, InitiatedBy::Assistant));
    $sent = $send();
    Dossiers::patchMessage($sent->id, ['status' => 'sent', 'local_date' => '2026-11-20', 'claims' => $claims]);
    Dossiers::patchMessage($send()->id, ['status' => 'withdrawn', 'claims' => $claims]);
    Dossiers::patchMessage($send()->id, ['status' => 'sent']);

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

    expect(Dossiers::of($this->company, CueSubject::JOB, $this->job, Appointments::at('2026-11-22 08:00'))['open_items'])->not->toHaveKey(DocumentItems::NAME)
        ->and(Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id, Appointments::at('2026-11-22 08:00'))['open_items'])->not->toHaveKey(DocumentItems::NAME);
});

it('zaplaceno a pak dobropis 2 000: uhrazená faktura se záporným zbytkem je ve složce jako přeplatek', function () {
    $invoice = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $invoice);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();

    $item = dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-22 08:00')[0] ?? [];

    expect($item)->toMatchArray(['document_id' => $invoice, 'billing_state' => 'paid', 'outstanding_hellers' => -200000, 'overpaid' => true])
        ->not->toHaveKey('days_overdue')
        ->and($item['payments'] ?? [])->toHaveCount(1);
});

it('uhrazená faktura bez přeplatku ve složce není a člověk (místnost) doklady ve složce nemá', function () {
    $paid = dossierDocumentIssued($this->company, $this->job, 1240000);
    dossierDocumentPaid($this->company, $this->owner->id, $paid);
    $open = dossierDocumentIssued($this->company, $this->job, 300000);
    $room = CreditNotes::room($this->company, $open);

    expect(array_column(dossierDocuments($this->company, CueSubject::JOB, $this->job, '2026-11-14 08:00') ?? [], 'document_id'))->toBe([$open])
        ->and(dossierDocuments($this->company, CueSubject::ROOM, $room, '2026-11-14 08:00'))->toBeNull();
});

it('doklad jiné firmy není nikdy ve složce zakázky ani firmy', function () {
    $mine = dossierDocumentIssued($this->company, $this->job, 1240000);
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    $otherJob = DocumentDrafts::job($other);
    $foreign = dossierDocumentIssued($other, $otherJob, 990000);

    expect(array_column(dossierDocuments($this->company, CueSubject::COMPANY, $this->company->id, '2026-11-22 08:00') ?? [], 'document_id'))->toBe([$mine])
        ->and(array_column(dossierDocuments($other, CueSubject::COMPANY, $other->id, '2026-11-22 08:00') ?? [], 'document_id'))->toBe([$foreign])
        ->and(fn () => dossierDocuments($this->company, CueSubject::JOB, $otherJob, '2026-11-22 08:00'))->toThrow(ModelNotFoundException::class);
});

it('nejvýš tolik dokladů, kolik je limit, od nejdřívější splatnosti', function () {
    $first = dossierDocumentIssued($this->company, $this->job, 100000);
    $second = dossierDocumentIssued($this->company, $this->job, 200000);
    dossierDocumentIssued($this->company, $this->job, 300000);
    $focus = CompanyContext::run($this->company->id, fn () => app(JobDossier::class)->focus($this->job));

    $items = CompanyContext::run($this->company->id, fn () => app(DocumentItems::class)->of($focus, CarbonImmutable::parse('2026-11-14 08:00', 'Europe/Prague'), 2));

    expect(array_column($items, 'document_id'))->toBe([$first, $second]);
});
