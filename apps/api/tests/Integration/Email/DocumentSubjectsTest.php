<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\HandoverProtocols\Messages\HandoverSignedTemplate;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkTemplate;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubjects;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;

/*
 * Věcný předmět e-mailu s doklady (#2007; zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“): moduly registru
 * `TemplateSubjects` pro šablony s odkazem do portálu. Předmět skládá kód z klíče a odkazu zprávy, bez modelu.
 *
 * | Situace | Předmět |
 * |---|---|
 * | faktura u zakázky (`invoice_issued`) | „Faktura 2026000001 – Koupelna Nováková“ |
 * | faktura bez zakázky, na kontakt (ADR 0002) | „Faktura 2026000001“ |
 * | faktura poslaná znovu (klíč karty „Poslat znovu?“) | týž předmět jako po vystavení |
 * | dobropis (`credit_note_issued`) | „Dobropis {číslo} – Koupelna Nováková“ |
 * | odeslaná nabídka (`quote_sent`) | „Nabídka – Koupelna Nováková“ |
 * | odkaz na přijetí nabídky (`quote_accept_link`) | „Přijetí nabídky – Koupelna Nováková“ |
 * | podepsaný předávací protokol (`handover_protocol_sent`) | „Předávací protokol – Koupelna Nováková“ |
 * | doklad z klíče nevyjde (cizí klíč, koncept) | jen druh dokladu, se zakázkou z odkazu |
 * | zpráva bez odkazu do portálu | jen co zpráva nese |
 * | faktura zákaznici se zapsaným e-mailem (poslaná e-mailem) | e-mail odejde s předmětem faktury, model se neptá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
});

afterEach(fn () => Outbound::resetClock());

/** Vystavená faktura (golden obsah z `CreditNotes::INVOICE`) u zakázky `$job`; s `$person` bez zakázky, na člověka. */
function documentSubjectInvoice(Company $company, string $job, ?string $person = null): Document
{
    $draft = DocumentDrafts::create($company, InvoiceType::NAME, $job);
    if ($person !== null) {
        CompanyActions::run($company, new RunStatement('update documents set job_id = null, person_id = ? where id = ?', [$person, $draft]));
    }

    return GoldenDocuments::issue($company, $draft, CreditNotes::INVOICE);
}

/** ID odkazu do portálu zakázky `$job` (bez ní na člověka) pro člověka `$person`. */
function documentSubjectLink(Company $company, ?string $job, string $person): string
{
    return CompanyContext::run($company->id, fn () => app(PortalLinks::class)->issueLinked(Actor::system($company->id), $job, $person, 'link-'.Str::uuid7()));
}

/** Předmět, který modul šablony `$template` dá zprávě s klíčem `$key` a odkazem `$link`. */
function documentSubjectOf(Company $company, string $template, ?string $key, ?string $link): string
{
    $message = (new RoomMessage)->forceFill(['company_id' => $company->id, 'template' => $template, 'idempotency_key' => $key, 'link_kind' => $link === null ? null : PortalMessageLink::NAME, 'link_ref' => $link]);

    return CompanyContext::run($company->id, fn (): string => app(TemplateSubjects::class)->get($template)->of($message));
}

it('faktura u zakázky, bez zakázky a poslaná znovu: druh, číslo a zakázka', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);
    $link = documentSubjectLink($this->company, $this->job, $this->customer);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($invoice), $link))->toBe('Faktura 2026000001 – Koupelna Nováková')
        ->and(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::resend($invoice, (string) Str::uuid7()), $link))->toBe('Faktura 2026000001 – Koupelna Nováková');

    // Faktura na kontakt bez zakázky (ADR 0002): odkaz je na člověka, předmět bez zakázky.
    $contact = documentSubjectInvoice($this->company, $this->job, $this->customer);
    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($contact), documentSubjectLink($this->company, null, $this->customer)))->toBe('Faktura 2026000002');
});

it('dobropis: druh, jeho číslo a zakázka', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);
    $credit = CreditNotes::issue($this->company, $invoice->id, [CreditNotes::quantity(2, '1')], -65000);
    $document = DocumentDrafts::load($this->company, CompanyActions::string($credit->data['document_id'] ?? null, 'Dobropis nevznikl: '.$credit->reason));
    $number = CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->typeOf($document)->documentNumber(2026, (int) $document->number));

    expect(documentSubjectOf($this->company, CreditNoteIssuedTemplate::NAME, IssuedMessageKey::of($document), documentSubjectLink($this->company, $this->job, $this->customer)))
        ->toBe("Dobropis {$number} – Koupelna Nováková");
});

it('nabídka, odkaz na přijetí a předávací protokol: co zpráva nese a zakázka', function (string $template, string $expected) {
    expect(documentSubjectOf($this->company, $template, 'some:key', documentSubjectLink($this->company, $this->job, $this->customer)))->toBe($expected);
})->with([
    'odeslaná nabídka' => [QuoteSentTemplate::NAME, 'Nabídka – Koupelna Nováková'],
    'odkaz na přijetí nabídky' => [QuoteAcceptLinkTemplate::NAME, 'Přijetí nabídky – Koupelna Nováková'],
    'podepsaný předávací protokol' => [HandoverSignedTemplate::NAME, 'Předávací protokol – Koupelna Nováková'],
]);

it('doklad z klíče nevyjde: předmět je jen druh dokladu se zakázkou', function (Closure $key) {
    $link = documentSubjectLink($this->company, $this->job, $this->customer);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, $key($this->company, $this->job), $link))->toBe('Faktura – Koupelna Nováková');
})->with([
    'bez klíče' => [fn () => null],
    'cizí klíč s ID vystaveného dokladu' => [fn (Company $company, string $job) => 'quote:'.documentSubjectInvoice($company, $job)->id.':sent_message'],
    'neexistující doklad' => [fn () => 'invoice:'.Str::uuid7().':issued_message'],
    'ID, které není UUID' => [fn () => 'invoice:abc:issued_message'],
    'koncept, nevystavený' => [fn (Company $company, string $job) => IssuedMessageKey::of(DocumentDrafts::load($company, DocumentDrafts::create($company, InvoiceType::NAME, $job)))],
]);

it('zpráva bez odkazu do portálu: jen co zpráva nese', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($invoice), null))->toBe('Faktura 2026000001')
        ->and(documentSubjectOf($this->company, QuoteSentTemplate::NAME, null, null))->toBe('Nabídka');
});

it('faktura zákaznici se zapsaným e-mailem: e-mail odejde s předmětem faktury a model se neptá', function () {
    $model = FakeModel::swap();
    Config::set('email.subject.write', true);
    Outbound::at('2026-11-06 10:00');
    People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jana.novakova@example.cz'));
    $invoice = documentSubjectInvoice($this->company, $this->job);

    $outcome = CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->company), $invoice, 'email', IssuedMessageKey::resend($invoice, (string) Str::uuid7()), false));
    Outbound::dispatch('2026-11-06 10:05');
    $sent = app(FakeEmailSender::class)->sent();

    expect($outcome->code)->toBeNull()
        ->and($sent)->toHaveCount(1)
        ->and([$sent[0]->to, $sent[0]->subject])->toBe(['jana.novakova@example.cz', 'Faktura 2026000001 – Koupelna Nováková'])
        ->and($model->prompts())->toBe([]);
});
