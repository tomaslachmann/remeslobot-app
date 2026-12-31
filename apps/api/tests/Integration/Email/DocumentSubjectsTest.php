<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\HandoverProtocols\Messages\HandoverSignedTemplate;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\Outbound\SendWhen;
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
use Tests\Support\Quotes;

/*
 * Věcný předmět e-mailu s doklady (#2007; zakladatel 14. 12. 2026: „predmet ma byt predmet emailu“): moduly registru
 * `TemplateSubjects` pro šablony s odkazem do portálu. Předmět skládá kód z klíče a tvrzení uložené zprávy, bez modelu.
 * Název zakázky se řídí týmž pravidlem jako tělo zprávy (#2004; rozhodnutí orchestrátora 15. 12. 2026): jen název
 * schválený řemeslníkem, který zpráva nese v tvrzení; jinak předmět jen říká, co zpráva nese.
 *
 * | Situace | Předmět |
 * |---|---|
 * | nabídka se schváleným názvem z karty (celá cesta `QuoteSentMessage::send`, e-mail) | „Nabídka – Koupelna Nováková“ |
 * | nabídka bez schváleného názvu (karta bez názvu, poptávka z textu zákazníka #738) | „Nabídka“ |
 * | faktura u zakázky, poprvé (celá cesta `IssuedDocumentMessage::send`, e-mail) i znovu | „Faktura 2026000001“ |
 * | faktura bez zakázky, na kontakt (ADR 0002) | „Faktura 2026000002“ |
 * | dobropis | „Dobropis {číslo}“ |
 * | odkaz na přijetí nabídky, podepsaný protokol | „Přijetí nabídky“, „Předávací protokol“ |
 * | kterákoli z pěti šablon s tvrzením schváleného názvu (společný základ) | „{co nese} – {název}“ |
 * | schválený název prázdný, jen bílé znaky / s CR/LF / delší než 40 znaků | bez oddělovače / jedna mezera / zkrácený s „…“ |
 * | text v tvrzení jiného druhu | název se nepoužije |
 * | doklad z klíče nevyjde (bez klíče, cizí klíč, doklad jiné firmy, není UUID, koncept) | jen druh dokladu |
 * | doklad bez splatnosti a způsobu platby | číslo dokladu dál vyjde |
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

/**
 * Předmět, který modul šablony `$template` dá zprávě s klíčem `$key`, odkazem `$link` a tvrzením se schváleným názvem
 * zakázky `$approvedTitle` (`null` = zpráva schválený název nenese).
 */
function documentSubjectOf(Company $company, string $template, ?string $key, ?string $link, ?string $approvedTitle = null): string
{
    $claims = $approvedTitle === null ? null : [['kind' => QuoteMessageClaim::APPROVED_JOB_TITLE, 'text' => $approvedTitle]];
    $message = (new RoomMessage)->forceFill(['company_id' => $company->id, 'template' => $template, 'idempotency_key' => $key, 'link_kind' => $link === null ? null : PortalMessageLink::NAME, 'link_ref' => $link, 'claims' => $claims]);

    return CompanyContext::run($company->id, fn (): string => app(TemplateSubjects::class)->get($template)->of($message));
}

/** Souhlas s kartou firmy `$company` se vstupem `$input`, jak ho dostane odeslání po souhlasu. */
function documentSubjectApproved(Company $company, array $input): ApprovedCommand
{
    return new ApprovedCommand($company->id, 'clen', (string) Str::uuid7(), 'otisk', new SubjectRef('job', 'zakazka'), $input, ['decision' => 'approve'], 'klic');
}

/** Předměty e-mailů, které odešly (falešný ovladač), po rozeslání fronty v `$at`. */
function documentSubjectSent(string $at): array
{
    Outbound::dispatch($at);

    return array_map(fn ($email) => [$email->to, $email->subject], app(FakeEmailSender::class)->sent());
}

it('nabídka celou cestou: schválený název z karty v předmětu, karta bez názvu jen „Nabídka“', function (array $preview, string $expected) {
    $model = FakeModel::swap();
    Config::set('email.subject.write', true);
    Outbound::at('2026-11-23 10:00');
    $quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $revision = Quotes::revision($this->company, $quote);
    $customer = CompanyContext::run($this->company->id, fn () => JobCustomer::of(Quotes::load($this->company, $quote)->job_id));
    People::run($this->company, new AddPersonIdentifier($customer, 'email', 'jan.novak@example.cz'));
    $input = ['quote_id' => $quote, 'channel' => 'email', 'preview' => $preview];

    app(QuoteSentMessage::class)->send(new Result(Outcome::Ok, null, ['revision_id' => $revision->id]), Outbound::tradesman($this->company), documentSubjectApproved($this->company, $input));

    expect(documentSubjectSent('2026-11-23 10:05'))->toBe([['jan.novak@example.cz', $expected]])
        ->and($model->prompts())->toBe([]);
})->with([
    'schválený název' => [['job_title' => 'Koupelna Nováková'], 'Nabídka – Koupelna Nováková'],
    'schválený název s CR/LF a dlouhý' => [['job_title' => "Koupelna\r\nNováková a k tomu celá chodba v přízemí"], 'Nabídka – Koupelna Nováková a k tomu celá chodba…'],
    'karta bez názvu' => [[], 'Nabídka'],
    'název jen z bílých znaků' => [['job_title' => " \n\t "], 'Nabídka'],
]);

it('faktura celou cestou poprvé po vystavení: číslo dokladu, bez neschváleného názvu zakázky', function () {
    $model = FakeModel::swap();
    Config::set('email.subject.write', true);
    Outbound::at('2026-11-06 10:00');
    People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jana.novakova@example.cz'));
    $invoice = documentSubjectInvoice($this->company, $this->job);

    CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->send(new Result(Outcome::Ok, null, ['document_id' => $invoice->id]), Outbound::tradesman($this->company), documentSubjectApproved($this->company, ['channel' => 'email'])));

    expect(documentSubjectSent('2026-11-06 10:05'))->toBe([['jana.novakova@example.cz', 'Faktura 2026000001']])
        ->and($model->prompts())->toBe([]);
});

it('faktura poslaná znovu celou cestou: týž předmět jako po vystavení', function () {
    $model = FakeModel::swap();
    Config::set('email.subject.write', true);
    Outbound::at('2026-11-06 10:00');
    People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jana.novakova@example.cz'));
    $invoice = documentSubjectInvoice($this->company, $this->job);

    $outcome = CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->company), $invoice, 'email', IssuedMessageKey::resend($invoice, (string) Str::uuid7()), SendWhen::ByRules));

    expect($outcome->code)->toBeNull()
        ->and(documentSubjectSent('2026-11-06 10:05'))->toBe([['jana.novakova@example.cz', 'Faktura 2026000001']])
        ->and($model->prompts())->toBe([]);
});

it('faktura u zakázky, bez zakázky a poslaná znovu: druh a číslo, název zakázky neschválený', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);
    $link = documentSubjectLink($this->company, $this->job, $this->customer);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($invoice), $link))->toBe('Faktura 2026000001')
        ->and(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::resend($invoice, (string) Str::uuid7()), $link))->toBe('Faktura 2026000001');

    // Faktura na kontakt bez zakázky (ADR 0002): odkaz je na člověka.
    $contact = documentSubjectInvoice($this->company, $this->job, $this->customer);
    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($contact), documentSubjectLink($this->company, null, $this->customer)))->toBe('Faktura 2026000002');
});

it('dobropis: druh a jeho číslo', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);
    $credit = CreditNotes::issue($this->company, $invoice->id, [CreditNotes::quantity(2, '1')], -65000);
    $document = DocumentDrafts::load($this->company, CompanyActions::string($credit->data['document_id'] ?? null, 'Dobropis nevznikl: '.$credit->reason));
    $number = CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->typeOf($document)->documentNumber(2026, (int) $document->number));

    expect(documentSubjectOf($this->company, CreditNoteIssuedTemplate::NAME, IssuedMessageKey::of($document), documentSubjectLink($this->company, $this->job, $this->customer)))
        ->toBe("Dobropis {$number}");
});

it('pět šablon se společným základem: název zakázky jen schválený, odkaz na zakázku ho nepřidá', function (string $template, string $what) {
    $link = documentSubjectLink($this->company, $this->job, $this->customer);

    expect(documentSubjectOf($this->company, $template, 'some:key', $link))->toBe($what)
        ->and(documentSubjectOf($this->company, $template, 'some:key', $link, 'Koupelna Nováková'))->toBe("{$what} – Koupelna Nováková")
        ->and(documentSubjectOf($this->company, $template, 'some:key', null, 'Koupelna Nováková'))->toBe("{$what} – Koupelna Nováková");
})->with([
    'faktura' => [InvoiceIssuedTemplate::NAME, 'Faktura'],
    'dobropis' => [CreditNoteIssuedTemplate::NAME, 'Dobropis'],
    'odeslaná nabídka' => [QuoteSentTemplate::NAME, 'Nabídka'],
    'odkaz na přijetí nabídky' => [QuoteAcceptLinkTemplate::NAME, 'Přijetí nabídky'],
    'podepsaný předávací protokol' => [HandoverSignedTemplate::NAME, 'Předávací protokol'],
]);

it('schválený název v tvrzení zprávy: prázdný bez oddělovače, zalomení jako mezera, dlouhý zkrácený', function (string $title, string $expected) {
    expect(documentSubjectOf($this->company, QuoteSentTemplate::NAME, null, null, $title))->toBe($expected);
})->with([
    'prázdný' => ['', 'Nabídka'],
    'jen bílé znaky' => [" \t\n ", 'Nabídka'],
    'CR/LF uvnitř' => ["Koupelna\r\nNováková", 'Nabídka – Koupelna Nováková'],
    'delší než 40 znaků' => [str_repeat('Koupelna ', 20), 'Nabídka – Koupelna Koupelna Koupelna Koupelna Kou…'],
]);

it('název zakázky jen z tvrzení schváleného názvu: text v tvrzení jiného druhu se nepoužije', function () {
    $message = (new RoomMessage)->forceFill(['company_id' => $this->company->id, 'template' => QuoteSentTemplate::NAME, 'claims' => [['kind' => 'invoice', 'text' => 'Koupelna Nováková']]]);

    expect(CompanyContext::run($this->company->id, fn (): string => app(TemplateSubjects::class)->get(QuoteSentTemplate::NAME)->of($message)))->toBe('Nabídka');
});

it('doklad z klíče nevyjde: předmět je jen druh dokladu', function (Closure $key) {
    $link = documentSubjectLink($this->company, $this->job, $this->customer);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, $key($this->company, $this->job), $link))->toBe('Faktura');
})->with([
    'bez klíče' => [fn () => null],
    'cizí klíč s ID vystaveného dokladu' => [fn (Company $company, string $job) => 'quote:'.documentSubjectInvoice($company, $job)->id.':sent_message'],
    'neexistující doklad' => [fn () => 'invoice:'.Str::uuid7().':issued_message'],
    'ID, které není UUID' => [fn () => 'invoice:abc:issued_message'],
    'koncept, nevystavený' => [fn (Company $company, string $job) => IssuedMessageKey::of(DocumentDrafts::load($company, DocumentDrafts::create($company, InvoiceType::NAME, $job)))],
]);

it('doklad a odkaz jiné firmy: modul neprozradí číslo ani zakázku', function () {
    $other = Companies::create('Cizí firma');
    $person = People::create($other, 'Petr Cizí', '+420602999888');
    $job = Jobs::create($other, $person, 'Tajná zakázka');
    $invoice = documentSubjectInvoice($other, $job);

    expect(documentSubjectOf($this->company, InvoiceIssuedTemplate::NAME, IssuedMessageKey::of($invoice), documentSubjectLink($other, $job, $person)))->toBe('Faktura')
        ->and(documentSubjectOf($this->company, QuoteSentTemplate::NAME, 'some:key', documentSubjectLink($other, $job, $person)))->toBe('Nabídka');
});

it('číslo dokladu nezávisí na platebních údajích: doklad bez splatnosti a způsobu platby číslo má', function () {
    $invoice = documentSubjectInvoice($this->company, $this->job);
    $withoutPayment = (clone $invoice)->forceFill(['due_date' => null, 'payment_method' => null]);

    expect(CompanyContext::run($this->company->id, fn () => IssuedPayment::numberOf($withoutPayment)))->toBe('2026000001')
        ->and(fn () => CompanyContext::run($this->company->id, fn () => IssuedPayment::of($withoutPayment)))->toThrow(LogicException::class);
});
