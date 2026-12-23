<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\PaymentQr\DocumentQr;
use App\Domain\Documents\PaymentQr\QrImage;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\TemplateImages\TemplateImages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use chillerlan\QRCode\QRCode;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * QR platba na zbytek v e-mailu s připomínkou platby (#1523; zakladatel 23. 12. 2026: „Připomínka QR na zbytek, portál
 * původní“). Celá cesta: myšlení připomene fakturu 12 400 Kč, zpráva odejde e-mailem přes falešný ovladač a QR se
 * z obrázku přečte zpět. Zákazník chce zprávy e-mailem. SMS obrázek nenese.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | první i další připomínka, zaplaceno 5 000 z 12 400 | text „na 7 400 Kč“ a QR na 7 400 Kč se stejným VS; QR dokladu dál na 12 400 Kč |
 * | nic nezaplaceno | QR na celou částku, tentýž jako na dokladu |
 * | dobropis na 2 000 | QR na 10 400 Kč |
 * | hotovostní faktura | bez QR |
 * | připomínka SMS | odejde jen text |
 * | zaplacená faktura, faktura jiné firmy, cizí klíč, zpráva bez klíče | modul obrázek nedá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    // Bez `Outbound::registerTestModules()`: ten e-mail nahrazuje testovacím odesláním, tady jde o skutečný `EmailTransport`.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install(granted: true);
    Outbound::at('2026-11-05 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->job = DocumentDrafts::job($this->company);
    Issuing::bankAccount($this->company);
    $this->invoice = InvoiceReminders::issued($this->company, $this->job);
    $this->room = CreditNotes::room($this->company, $this->invoice);
    $this->person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    expect(People::run($this->company, new AddPersonIdentifier($this->person, 'email', 'jan.novak@example.cz'))->ok())->toBeTrue()
        ->and(People::run($this->company, new SetPreferredChannel($this->person, 'email'))->ok())->toBeTrue();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Řemeslník zapíše platbu `$amount` haléřů k faktuře scény; `null` = celý zbytek. */
function reminderQrPaid(object $test, ?int $amount = null): void
{
    expect(CompanyActions::run($test->company, new RecordManualPayment($test->invoice, $amount), actor: Actor::tradesman($test->company->id, $test->tradesman))->ok())->toBeTrue();
}

/** Myšlení ráno `$day` připomene fakturu `$invoice` šablonou `$template` a zpráva hned odejde. */
function reminderQrSent(object $test, string $invoice, string $template = InvoiceReminderTemplate::NAME, string $day = '2026-11-23'): void
{
    Outbound::at("{$day} 09:00");
    InvoiceReminders::thought($test->company, $test->job, $invoice, $template);
    Outbound::dispatch("{$day} 09:05");
    $messages = InvoiceReminders::messages($test->company, $test->room);

    expect(end($messages))->template->toBe($template)->status->toBe(OutboundStatus::Sent);
}

/** Platební řetězec přečtený z jediného obrázku e-mailu `$email`. */
function reminderQrRead(EmailMessage $email): string
{
    expect($email->images)->toHaveCount(1);

    return (string) (new QRCode)->readFromBlob($email->images[0]->content);
}

/** Platební řetězec faktury `$invoice`, jak ho má PDF a portál. */
function reminderQrOfDocument(Company $company, string $invoice): string
{
    return (string) CompanyContext::run($company->id, fn () => DocumentQr::of(Document::query()->findOrFail($invoice)));
}

/** Obrázek, který registr dá zprávě šablony `$template` s klíčem `$key`. */
function reminderQrImage(Company $company, string $template, ?string $key): ?string
{
    return CompanyContext::run($company->id, fn () => app(TemplateImages::class)->find($template)?->png(
        (new RoomMessage)->forceFill(['company_id' => $company->id, 'template' => $template, 'idempotency_key' => $key]),
    ));
}

it('po částečné platbě nese první i další připomínka QR na zbytek se stejným VS a QR dokladu se nemění', function (string $template) {
    $document = reminderQrOfDocument($this->company, $this->invoice);
    if ($template === InvoiceNextReminderTemplate::NAME) {
        reminderQrSent($this, $this->invoice);
    }
    reminderQrPaid($this, 500000);

    reminderQrSent($this, $this->invoice, $template, '2026-11-24');
    $emails = app(FakeEmailSender::class)->sent();
    $email = end($emails);

    expect($document)->toContain('*AM:12400.00*', '*X-VS:2026000001')
        ->and($email->to)->toBe('jan.novak@example.cz')
        ->and($email->text)->toContain('2026000001 na 7 400 Kč')
        ->and(reminderQrRead($email))->toBe(str_replace('AM:12400.00', 'AM:7400.00', $document))
        ->and($email->images[0])->contentId->toBe($template)->fileName->toBe('QR platba.png')->alt->toBe('QR platba')
        ->and(reminderQrOfDocument($this->company, $this->invoice))->toBe($document);
})->with([InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME]);

it('bez platby je QR připomínky tentýž jako na dokladu', function () {
    reminderQrSent($this, $this->invoice);

    expect(reminderQrRead(app(FakeEmailSender::class)->sent()[0]))->toBe(reminderQrOfDocument($this->company, $this->invoice));
});

it('po dobropisu na část je QR na to, co opravdu zbývá', function () {
    expect(CreditNotes::issue($this->company, $this->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();

    reminderQrSent($this, $this->invoice);
    $email = app(FakeEmailSender::class)->sent()[0];

    expect($email->text)->toContain('na 10 400 Kč')
        ->and(reminderQrRead($email))->toContain('*AM:10400.00*', '*X-VS:2026000001');
});

it('připomínka hotovostní faktury odejde bez QR', function () {
    $cash = InvoiceReminders::issued($this->company, $this->job, PaymentMethod::Cash);

    reminderQrSent($this, $cash);
    $emails = app(FakeEmailSender::class)->sent();

    expect($emails)->toHaveCount(1)
        ->and($emails[0]->text)->toContain('2026000002 na 12 400 Kč')
        ->and($emails[0]->images)->toBe([])
        ->and($emails[0]->html())->toBeNull();
});

it('připomínka SMS odejde jen s textem', function () {
    expect(People::run($this->company, new SetPreferredChannel($this->person, 'sms'))->ok())->toBeTrue();
    reminderQrPaid($this, 500000);

    reminderQrSent($this, $this->invoice);

    expect(app(FakeEmailSender::class)->sent())->toBe([])
        ->and(Outbound::sms())->toHaveCount(1)
        ->and(Outbound::sms()[0]['text'])->toContain('2026000001 na 7 400 Kč');
});

it('zaplacená faktura, faktura jiné firmy, cizí klíč ani zpráva bez klíče QR nedají', function (string $template) {
    $other = Companies::create('Cizí firma');
    $otherJob = DocumentDrafts::job($other);
    Issuing::bankAccount($other);
    $foreign = InvoiceReminders::issued($other, $otherJob);
    $own = ReminderMessageKey::of('klic', $this->invoice);

    expect(reminderQrImage($this->company, $template, $own))->toBe(QrImage::png(reminderQrOfDocument($this->company, $this->invoice)))
        ->and(reminderQrImage($this->company, $template, ReminderMessageKey::of('klic', $foreign)))->toBeNull()
        ->and(reminderQrImage($this->company, $template, 'test:other'))->toBeNull()
        ->and(reminderQrImage($this->company, $template, null))->toBeNull();

    reminderQrPaid($this);

    expect(reminderQrImage($this->company, $template, $own))->toBeNull();
})->with([InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME]);
