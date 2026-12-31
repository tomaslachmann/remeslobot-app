<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedQr;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailImage;
use App\Domain\Email\EmailMessage;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImage;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use chillerlan\QRCode\QRCode;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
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
 * Platební QR v těle e-mailu s fakturou (#1595): zpráva „Posílám vám fakturu“ odchází e-mailem s QR téže částky jako
 * v PDF a v portálu, modulem registru `TemplateImages`. Celá cesta `IssuedDocumentMessage::send` → fronta → falešný
 * ovladač, který obrázek zaznamená. Text šablony se nemění; SMS QR nenese (je v portálu, #278).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | faktura převodem e-mailem | e-mail s textem, odkazem a jedním obrázkem: PNG kódu `DocumentQr::of()`, popis „QR platba“ |
 * | faktura převodem SMS | SMS s odkazem, e-mail žádný |
 * | hotovostní faktura e-mailem | bez obrázku, jen text |
 * | faktura po částečné platbě poslaná znovu | tentýž QR na celou částku (faktura je neměnná, zakladatel 4. 12. 2026) |
 * | doklad jiné firmy, cizí klíč, koncept | modul obrázek nedá |
 * | dobropis | modul nemá, bez obrázku |
 * | čtení obrázku vyhodí výjimku | e-mail odejde jen s textem, výjimka je nahlášená |
 * | tělo s obrázkem | text escapovaný, řádky zůstávají, adresa portálu je odkaz, obrázek odkazem `cid:` s popisem; bez obrázku tělo HTML není |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::at('2026-11-06 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jana.novakova@example.cz'));
});

afterEach(fn () => Outbound::resetClock());

/** Text první zprávy zákazníkovi (s představením) až po odkaz do portálu; stejný e-mailem i SMS. */
const INVOICE_QR_TEXT = 'Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy. Posílám vám fakturu na 15 130 Kč se splatností 19. listopadu, variabilní symbol 2026000001. Fakturu, PDF i QR platbu najdete tady: ';

/**
 * Vystavená faktura s golden obsahem `CreditNotes::INVOICE` (15 130 Kč převodem) u zakázky `$job`; `$input` obsah přepíše.
 *
 * @param  array<string, mixed>  $input
 */
function invoiceQrInvoice(Company $company, string $job, array $input = []): Document
{
    return GoldenDocuments::issue($company, DocumentDrafts::create($company, InvoiceType::NAME, $job), [...CreditNotes::INVOICE, ...$input]);
}

/** Souhlas s kartou „Vystavit a poslat“ faktury `$invoice` kanálem `$channel`: zpráva zákazníkovi se zařadí. */
function invoiceQrSend(Company $company, Document $invoice, string $channel = 'email'): void
{
    $command = new ApprovedCommand($company->id, 'clen', (string) Str::uuid7(), 'otisk', new SubjectRef('job', 'zakazka'), ['channel' => $channel], ['decision' => 'approve'], 'klic');

    CompanyContext::run($company->id, fn () => app(IssuedDocumentMessage::class)->send(new Result(Outcome::Ok, null, ['document_id' => $invoice->id]), Outbound::tradesman($company), $command));
}

/** @return list<EmailMessage> odeslané e-maily (falešný ovladač) po rozeslání fronty v `$at` */
function invoiceQrEmails(string $at = '2026-11-06 10:05'): array
{
    Outbound::dispatch($at);

    return app(FakeEmailSender::class)->sent();
}

/** PNG kódu, který má faktura `$invoice` v PDF a v portálu. */
function invoiceQrExpected(Company $company, Document $invoice): string
{
    return QrImage::png((string) CompanyContext::run($company->id, fn () => DocumentQr::of($invoice)));
}

it('faktura převodem e-mailem: text s odkazem beze změny a v těle QR téže částky jako na dokladu', function () {
    $invoice = invoiceQrInvoice($this->company, $this->job);
    invoiceQrSend($this->company, $invoice);

    $emails = invoiceQrEmails();
    $png = invoiceQrExpected($this->company, $invoice);
    $code = (string) CompanyContext::run($this->company->id, fn () => DocumentQr::of($invoice));
    $url = Str::afterLast($emails[0]->text, ' ');

    expect($emails)->toHaveCount(1)
        ->and($emails[0]->to)->toBe('jana.novakova@example.cz')
        ->and($emails[0]->text)->toStartWith(INVOICE_QR_TEXT)
        ->and($emails[0]->text)->toContain('/p/')
        ->and($emails[0]->attachments)->toBe([])
        ->and($emails[0]->images)->toHaveCount(1)
        ->and($emails[0]->images[0])->toBeInstanceOf(EmailImage::class)
        ->contentId->toBe(InvoiceIssuedTemplate::NAME)
        ->fileName->toBe('QR platba.png')
        ->alt->toBe('QR platba')
        ->and($emails[0]->images[0]->content)->toBe($png)
        ->and(str_starts_with($png, "\x89PNG\r\n\x1a\n"))->toBeTrue()
        // Obrázek přečtený zpět jako QR nese přesně platební kód dokladu: hlídá i kreslení, ne jen shodu s `QrImage`.
        ->and((string) (new QRCode)->readFromBlob($emails[0]->images[0]->content))->toBe($code)
        ->and($code)->toContain('AM:15130.00', 'X-VS:2026000001')
        ->and($emails[0]->html())->toContain('<img src="cid:invoice_issued" alt="QR platba"', 'Posílám vám fakturu na 15 130 Kč')
        ->and($url)->toContain('/p/')
        ->and($emails[0]->html())->toContain('najdete tady: <a href="'.$url.'">'.$url.'</a></p>');
});

it('faktura převodem SMS: SMS s odkazem, QR zůstává v portálu a e-mail neodejde', function () {
    $invoice = invoiceQrInvoice($this->company, $this->job);
    invoiceQrSend($this->company, $invoice, 'sms');

    expect(invoiceQrEmails())->toBe([])
        ->and(Outbound::sms())->toHaveCount(1)
        ->and(Outbound::sms()[0]['text'])->toStartWith(INVOICE_QR_TEXT);
});

it('hotovostní faktura e-mailem: bez QR, jen text', function () {
    $invoice = invoiceQrInvoice($this->company, $this->job, ['payment_method' => 'cash']);
    invoiceQrSend($this->company, $invoice);

    $emails = invoiceQrEmails();

    expect($emails)->toHaveCount(1)
        ->and($emails[0]->text)->toContain('Fakturu i PDF najdete tady: ')
        ->and($emails[0]->images)->toBe([])
        ->and($emails[0]->html())->toBeNull();
});

it('faktura po částečné platbě poslaná znovu: tentýž QR na celou částku, platby se faktury netýkají', function () {
    $invoice = invoiceQrInvoice($this->company, $this->job);
    invoiceQrSend($this->company, $invoice);
    $first = invoiceQrEmails()[0];
    $paid = CompanyActions::run($this->company, new RecordManualPayment($invoice->id, 500000), actor: Outbound::tradesman($this->company));
    expect($paid->ok())->toBeTrue((string) $paid->reason);

    $outcome = CompanyContext::run($this->company->id, fn () => app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->company), $invoice, 'email', IssuedMessageKey::resend($invoice, (string) Str::uuid7()), SendWhen::ByRules));
    $emails = invoiceQrEmails('2026-11-06 10:10');

    expect($outcome->code)->toBeNull()
        ->and($emails)->toHaveCount(2)
        ->and($emails[1]->images)->toHaveCount(1)
        ->and($emails[1]->images[0]->content)->toBe($first->images[0]->content)
        ->and($emails[1]->images[0]->content)->toBe(invoiceQrExpected($this->company, $invoice));
});

it('doklad jiné firmy, cizí klíč ani koncept obrázek nedají; vlastní faktura ano a dobropis modul nemá', function () {
    $other = Companies::create('Cizí firma');
    $foreign = invoiceQrInvoice($other, Jobs::create($other, People::create($other, 'Petr Cizí', '+420602555222'), 'Cizí zakázka'));
    $own = invoiceQrInvoice($this->company, $this->job);
    $draft = DocumentDrafts::create($this->company, InvoiceType::NAME, $this->job);
    $of = fn (?string $key) => CompanyContext::run($this->company->id, fn () => app(InvoiceIssuedQr::class)->png(
        (new RoomMessage)->forceFill(['company_id' => $this->company->id, 'template' => InvoiceIssuedTemplate::NAME, 'idempotency_key' => $key]),
    ));

    expect($of(IssuedMessageKey::of($own)))->toBe(invoiceQrExpected($this->company, $own))
        ->and($of(IssuedMessageKey::resend($own, (string) Str::uuid7())))->toBe(invoiceQrExpected($this->company, $own))
        ->and($of(IssuedMessageKey::of($foreign)))->toBeNull()
        ->and($of("invoice:{$draft}:issued_message"))->toBeNull()
        ->and($of('some:key'))->toBeNull()
        ->and($of(null))->toBeNull()
        ->and(app(TemplateImages::class)->find(CreditNoteIssuedTemplate::NAME))->toBeNull();
});

it('čtení obrázku vyhodí výjimku: e-mail odejde jen s textem a výjimka je nahlášená', function () {
    Exceptions::fake();
    app()->bind(TemplateImages::class, fn () => new TemplateImages([new readonly class implements TemplateImage
    {
        public function name(): string
        {
            return InvoiceIssuedTemplate::NAME;
        }

        public function png(RoomMessage $message): ?string
        {
            throw new RuntimeException('QR nejde složit.');
        }

        public function label(): string
        {
            return 'QR platba';
        }
    }]));
    invoiceQrSend($this->company, invoiceQrInvoice($this->company, $this->job));

    $emails = invoiceQrEmails();

    expect($emails)->toHaveCount(1)
        ->and($emails[0]->images)->toBe([])
        ->and($emails[0]->text)->toContain('/p/');
    Exceptions::assertReported(RuntimeException::class);
});

it('tělo s obrázkem: text escapovaný a po řádcích, obrázek odkazem cid s popisem; bez obrázku tělo HTML není', function () {
    $image = new EmailImage('qr', 'QR platba.png', 'png', 'QR "platba" <tady>');
    $with = new EmailMessage(null, 'a@example.cz', 'b@example.cz', 'Faktura', "Dobrý den,\n<b>faktura</b> & odkaz: https://remeslobot.cz/p/a_b?x=1&y=2 a ftp://x.cz", 'ref', [], [$image]);

    expect($with->html())->toBe('<p>Dobrý den,<br>'."\n".'&lt;b&gt;faktura&lt;/b&gt; &amp; odkaz: <a href="https://remeslobot.cz/p/a_b?x=1&amp;y=2">https://remeslobot.cz/p/a_b?x=1&amp;y=2</a> a ftp://x.cz</p><p><img src="cid:qr" alt="QR &quot;platba&quot; &lt;tady&gt;" width="220"></p>')
        ->and($with->plain())->images->toBe([])->attachments->toBe([])->text->toBe($with->text)->reference->toBe('ref')
        ->and($with->plain()->html())->toBeNull();
});
