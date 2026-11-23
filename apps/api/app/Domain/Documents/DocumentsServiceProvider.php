<?php

namespace App\Domain\Documents;

use App\Domain\Documents\Events\DocumentDraftCreated;
use App\Domain\Documents\Events\DocumentDraftDeleted;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Documents\Types\DocumentType;
use App\Domain\Documents\Types\DocumentTypes;
use App\Domain\Documents\Types\Invoice\InvoiceType;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul dokladů (CONTEXT: Doklad): typy dokladu a typy událostí. Režimy DPH a základy ceny se
 * registrují samy ve svých registrech, protože výpočet součtů běží bez kontejneru.
 */
final class DocumentsServiceProvider extends ServiceProvider
{
    /** Typy dokladu ({@see DocumentType}) se registrují pod tímto tagem. */
    public const string TYPES = 'documents.types';

    public function register(): void
    {
        $this->app->tag([InvoiceType::class, CreditNoteType::class], self::TYPES);
        DocumentTypes::bind($this->app, self::TYPES);

        $this->app->tag([DocumentDraftCreated::class, DocumentDraftDeleted::class, DocumentIssued::class, PaymentRecorded::class, PaymentReversed::class], EventsServiceProvider::TYPES);
    }
}
