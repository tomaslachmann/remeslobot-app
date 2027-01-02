<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Events\DocumentAssignedToJob;
use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\Events\DocumentDraftDeleted;
use App\Domain\Documents\Events\DocumentDraftRevised;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\DocumentPdfRendered;
use App\Domain\Documents\Events\DocumentPdfRenderFailed;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Files\Retention\DocumentRetention;
use App\Domain\Documents\Files\Subject\DocumentSubject;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedQr;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Messages\Issued\Subject\CreditNoteIssuedSubject;
use App\Domain\Documents\Messages\Issued\Subject\InvoiceIssuedSubject;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Outdated\OutdatedReminderNotices;
use App\Domain\Documents\Messages\Reminder\Qr\InvoiceReminderQr;
use App\Domain\Documents\Messages\Reminder\Subject\InvoiceReminderSubject;
use App\Domain\Documents\Pdf\Fake\FakeRenderer;
use App\Domain\Documents\Pdf\PdfRenderer;
use App\Domain\Documents\Pdf\PdfRenderers;
use App\Domain\Documents\Pdf\Typst\TypstRenderer;
use App\Domain\Documents\PersonErasure\DocumentsErasureStep;
use App\Domain\Documents\PersonMerge\DocumentsMergeStep;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Documents\Rendering\RenderIssuedDocuments;
use App\Domain\Documents\Rendering\SentWithoutPdf;
use App\Domain\Documents\Story\DocumentStory;
use App\Domain\Documents\Story\Sources\CreditNoteSource;
use App\Domain\Documents\Story\Sources\DocumentEventSource;
use App\Domain\Documents\Story\Sources\PaymentEventSource;
use App\Domain\Documents\Story\Sources\SentMessageSource;
use App\Domain\Documents\Story\StorySource;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\Files\FilesServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\ServiceProvider;
use LogicException;

/**
 * Modul dokladů (CONTEXT: Doklad): typy dokladu, typy událostí, render PDF a jeho uložení po vystavení, šablona zprávy
 * s fakturou. Režimy DPH a základy ceny se registrují samy ve svých registrech, protože výpočet součtů běží bez kontejneru.
 */
final class DocumentsServiceProvider extends ServiceProvider
{
    /** Typy dokladu ({@see DocumentType}) se registrují pod tímto tagem. */
    public const string TYPES = 'documents.types';

    /** Předmět e-mailu další připomínky platby: týž modul jako u první, pod jménem její šablony. */
    private const string NEXT_REMINDER_SUBJECT = 'documents.next_reminder_subject';

    /** Platební QR další připomínky platby: týž modul jako u první, pod jménem její šablony. */
    private const string NEXT_REMINDER_QR = 'documents.next_reminder_qr';

    /** Adaptéry renderu PDF ({@see PdfRenderer}) se registrují pod tímto tagem. */
    public const string PDF_RENDERERS = 'documents.pdf_renderers';

    /** Zdroje kroků příběhu dokladu ({@see StorySource}) se registrují pod tímto tagem. */
    public const string STORY_SOURCES = 'documents.story_sources';

    public function register(): void
    {
        $this->app->tag([InvoiceType::class, CreditNoteType::class], self::TYPES);
        DocumentTypes::bind($this->app, self::TYPES);

        $this->app->tag([DocumentAssignedToJob::class, DocumentDraftCreated::class, DocumentDraftDeleted::class, DocumentDraftRevised::class, DocumentIssued::class, DocumentPdfRendered::class, DocumentPdfRenderFailed::class, PaymentRecorded::class, PaymentReversed::class], EventsServiceProvider::TYPES);

        // PDF vystaveného dokladu (#1452): render po vystavení a soubor, který patří dokladu.
        $this->app->tag([RenderIssuedDocuments::class, SentWithoutPdf::class], EventsServiceProvider::CONSUMERS);
        $this->app->tag([DocumentSubject::class], FilesServiceProvider::SUBJECTS);
        $this->app->tag([DocumentRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        // Zpráva zákazníkovi s fakturou (#277) a s dobropisem (#1447) po vystavení jsou moduly registru šablon odchozích zpráv.
        $this->app->tag([InvoiceIssuedTemplate::class, CreditNoteIssuedTemplate::class], RoomsServiceProvider::TEMPLATES);
        // Připomínka platby faktury (#53), další po ní (#1522) a jejich přeověření před odesláním: zaplacené se nepřipomíná a otázka řemeslníkovi, jestli zákazník zaplatil, má přednost (#1522).
        $this->app->tag([InvoiceReminderTemplate::class, InvoiceNextReminderTemplate::class], RoomsServiceProvider::TEMPLATES);
        $this->app->tag([InvoiceStillOpenRecheck::class, PaymentQuestionRecheck::class], RoomsServiceProvider::RECHECKS);
        $this->app->tag([OutdatedReminderNotices::class], EventsServiceProvider::CONSUMERS);
        // Jejich věcný předmět e-mailu: druh dokladu, číslo a zakázka (#2007), u připomínky číslo faktury (#53).
        $this->app->bind(self::NEXT_REMINDER_SUBJECT, fn () => new InvoiceReminderSubject(InvoiceNextReminderTemplate::NAME));
        $this->app->tag([InvoiceIssuedSubject::class, CreditNoteIssuedSubject::class, InvoiceReminderSubject::class, self::NEXT_REMINDER_SUBJECT], RoomsServiceProvider::TEMPLATE_SUBJECTS);
        // Platební QR v těle e-mailu: s fakturou na celou částku (#1595), s připomínkou platby na zbytek (#1523).
        $this->app->bind(self::NEXT_REMINDER_QR, fn () => new InvoiceReminderQr(InvoiceNextReminderTemplate::NAME));
        $this->app->tag([InvoiceIssuedQr::class, InvoiceReminderQr::class, self::NEXT_REMINDER_QR], RoomsServiceProvider::TEMPLATE_IMAGES);
        // Doklady bez zakázky přejdou při sloučení lidí na výsledného člověka (koncepty #1885, vystavené #1882).
        $this->app->tag([DocumentsMergeStep::class], PeopleServiceProvider::MERGE_STEPS);
        $this->app->tag([DocumentsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);

        // Příběh vystaveného dokladu (#1511): kroky čte z logu událostí; zdroje jsou moduly pod tagem.
        $sources = [
            'issued' => fn (Application $app) => new DocumentEventSource($app->make(EventLog::class), 'issued', DocumentIssued::class),
            'pdf_ready' => fn (Application $app) => new DocumentEventSource($app->make(EventLog::class), 'pdf_ready', DocumentPdfRendered::class),
            'sent' => fn (Application $app) => new SentMessageSource($app->make(EventLog::class)),
            'payment_recorded' => fn (Application $app) => new PaymentEventSource($app->make(EventLog::class), 'payment_recorded', PaymentRecorded::class),
            'payment_reversed' => fn (Application $app) => new PaymentEventSource($app->make(EventLog::class), 'payment_reversed', PaymentReversed::class),
            'correction' => fn (Application $app) => new CreditNoteSource($app->make(EventLog::class)),
        ];
        foreach ($sources as $step => $make) {
            $this->app->bind(self::STORY_SOURCES.".{$step}", $make);
            $this->app->tag([self::STORY_SOURCES.".{$step}"], self::STORY_SOURCES);
        }
        $this->app->bind(DocumentStory::class, function (Application $app): DocumentStory {
            /** @var iterable<StorySource> $stories */
            $stories = $app->tagged(self::STORY_SOURCES);

            return new DocumentStory($stories);
        });

        // Jedna instance fake renderu: test v ní nasimuluje selhání a přečte zdroje.
        $this->app->singleton(FakeRenderer::class);
        $this->app->tag([TypstRenderer::class, FakeRenderer::class], self::PDF_RENDERERS);
        PdfRenderers::bind($this->app, self::PDF_RENDERERS);
        $this->app->bind(PdfRenderer::class, function (Application $app): PdfRenderer {
            $renderer = $app->make(PdfRenderers::class)->get(Config::string('documents.pdf.renderer'));
            // Fake místo PDF vrací otisk zdroje: jen pro testy a vývoj.
            if ($renderer instanceof FakeRenderer && ! $app->environment(['testing', 'local'])) {
                throw new LogicException('Fake render PDF (DOCUMENTS_PDF_RENDERER=fake) jde použít jen v testech a lokálním vývoji.');
            }

            return $renderer;
        });
    }
}
