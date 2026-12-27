<?php

namespace App\Domain\Documents\Rechecks\InvoiceStillOpen;

use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Documents\Actions\SettleInvoiceReminder;
use App\Domain\Documents\Messages\Reminder\DocumentReminders;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Rooms\Outbound\Rechecks\HoldsAgain;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka platby faktury (#53; první i další) čeká na odeslání (tiché hodiny, okno na vrácení) a faktura mezitím přestala být
 * otevřená, nebo by připomínka dnes chtěla jiný zbytek: řemeslník zapsal platbu nebo její část, nebo k ní vyšel
 * dobropis ({@see RemindableInvoice}). Zaplacené se nepřipomíná (příběh 103) a stará částka se zákazníkovi neposílá
 * (review #2074 S1), proto zpráva neodejde ani se souhlasem řemeslníka; Bára může hned poslat novou se správným
 * zbytkem. Pravidlo je totéž jako při schválení karty: šablona z aktuální faktury musí vyjít přesně jako text, který
 * zpráva nese (za pozdravem z převzetí). Fakturu nese klíč zprávy ({@see ReminderMessageKey}); ostatních zpráv se to
 * netýká. Stejným pravidlem se ptá odpověď „Nezaplatil, připomeň“, než schválenou připomínku pustí
 * ({@see SettleInvoiceReminder}, #1522).
 *
 * Po stornu platby (#2448) se zastavená připomínka nenabídne a po „ano“ neodejde, když po ní k téže faktuře odešla nebo
 * čeká jiná ({@see DocumentReminders::followed()}): zákazník by dostal dvě.
 */
final readonly class InvoiceStillOpenRecheck implements HoldsAgain
{
    /** Karta po „ano“, když mezitím odešla nebo čeká jiná připomínka. TODO(#746): text pro model bez evalu. */
    public const string FOLLOWED = 'Neodešla, protože k téže faktuře mezitím odešla nebo čeká na odeslání jiná připomínka.';

    public function __construct(private MessageTemplates $templates, private CustomerPersonas $personas, private DocumentReminders $reminders) {}

    public function name(): string
    {
        return 'invoice_not_open';
    }

    /** Připomínka zaplacené faktury ani se starou částkou neplatí ani se souhlasem řemeslníka. */
    public function askOnRetry(): bool
    {
        return false;
    }

    public function whyNotAgain(RoomMessage $message): ?string
    {
        return match (true) {
            ! $this->stillValid($message) => self::STALE,
            $this->reminders->followed($message) => self::FOLLOWED,
            default => null,
        };
    }

    public function stillValid(RoomMessage $message): bool
    {
        $id = ReminderMessageKey::documentId((string) $message->idempotency_key);
        if ($id === null) {
            return true;
        }
        $company = Company::current();
        $document = RemindableInvoice::find($id);
        $claim = $document === null ? null : RemindableInvoice::claim($document, $company->timezone->localDate(now()));
        $text = $claim === null ? null : $this->templates->render((string) $message->template, $claim)->text($this->personas->of($company->id));

        return $text !== null && str_ends_with((string) $message->body, $text);
    }
}
