<?php

namespace App\Domain\Documents\Messages\Reminder\Subject;

use App\Domain\CustomerPortal\Messages\Subject\PortalTemplateSubject;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Rooms\Outbound\TemplateSubjects\TemplateSubject;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět e-mailu s připomínkou platby faktury (#53, review #2074 S2): z kódu, bez modelu, ať v předmětu nikdy nestojí
 * „upomínka“ (rozhodnutí 14. 12. 2026: předmět věcný). Číslo faktury, jak je na dokladu ({@see IssuedPayment::numberOf()},
 * týž zdroj jako předmět zprávy s vystavenou fakturou), `„Faktura 2026000001 – připomenutí platby“`. Faktura je z klíče
 * zprávy ({@see ReminderMessageKey}); když z něj nevyjde, předmět je jen `„Připomenutí platby“`.
 */
final readonly class InvoiceReminderSubject implements TemplateSubject
{
    /** @param  string  $template  šablona připomínky, které předmět patří: první, nebo další (registruje provider) */
    public function __construct(private string $template = InvoiceReminderTemplate::NAME) {}

    public function name(): string
    {
        return $this->template;
    }

    public function of(RoomMessage $message): string
    {
        $id = ReminderMessageKey::documentId((string) $message->idempotency_key);
        $document = $id === null ? null : RemindableInvoice::find($id);
        $number = $document === null ? null : IssuedPayment::numberOf($document);

        return $number === null ? 'Připomenutí platby' : "Faktura {$number}".PortalTemplateSubject::SEPARATOR.'připomenutí platby';
    }
}
