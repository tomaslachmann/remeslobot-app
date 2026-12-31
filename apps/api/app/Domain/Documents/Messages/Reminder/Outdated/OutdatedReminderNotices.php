<?php

namespace App\Domain\Documents\Messages\Reminder\Outdated;

use App\Domain\Company\Company;
use App\Domain\Documents\Actions\SettleInvoiceReminder;
use App\Domain\Documents\Messages\Reminder\RemindableInvoice;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Events\Consumer;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\TradesmanNotices;
use App\Domain\Quotes\Messages\Outdated\OutdatedQuoteNotices;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\RoomMessage;

/**
 * Schválená připomínka platby neodešla, protože se na faktuře mezitím změnilo, kolik zbývá zaplatit
 * ({@see InvoiceStillOpenRecheck}): Bára to řekne řemeslníkovi u zákazníka a řekne, kolik zbývá (zakladatel 26. 12. 2026:
 * „Říct u částečné platby (Doporučeno)“). Když nezbývá nic, mlčí: zaplacené se nepřipomíná. Připomínka, kterou Bára
 * zahájila sama a řemeslník ji neschválil, sem nepatří (schválená je stejná jako u vrácené změny, ADR 0050).
 *
 * Mluví jen o zastavení před odesláním. Starou připomínku, kterou stáhla odpověď „Nezaplatil, připomeň“
 * ({@see SettleInvoiceReminder}), hned nahradí karta s novou částkou.
 */
final readonly class OutdatedReminderNotices implements Consumer
{
    /** Číslo faktury, {@see OutdatedQuoteNotices::AGAIN} u opakovaného pokusu zprávy, o které se neví, jestli došla (jinak nic), a zbytek. */
    public const string CHANGED = 'Na faktuře %s se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi připomínka s původní částkou %sneodešla. Teď zbývá %s. Mám mu připomenout zbytek?';

    public function __construct(private TradesmanNotices $notices) {}

    public function name(): string
    {
        return 'documents.outdated_reminder_notices';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $recheck = app(InvoiceStillOpenRecheck::class);
        // Den firmy nese jen stažení při převzetí ({@see MessageStatusChanged}).
        if (! $event->is(MessageStatusChanged::class) || ($event->payload['reason'] ?? null) !== $recheck->name() || ($event->payload['local_date'] ?? null) === null) {
            return;
        }
        $message = RoomMessage::query()->find($event->aggregateId);
        // Když částka mezitím zase platí (storno), není co říct: na zprávu se Bára zeptá.
        if ($message === null || ($message->proposal_id === null && $message->confirmed_at === null) || $recheck->stillValid($message)) {
            return;
        }
        $this->notices->raise($event->companyId, CueSubject::ROOM, $message->room_id, "outdated_reminder:{$event->id}", About::always(AlwaysAlert::UnfinishedTask), fn (): ?string => self::text($message));
    }

    private static function text(RoomMessage $message): ?string
    {
        $document = RemindableInvoice::find((string) ReminderMessageKey::documentId((string) $message->idempotency_key));
        $claim = $document === null ? null : RemindableInvoice::claim($document, Company::current()->today());

        return $claim === null ? null : sprintf(self::CHANGED, $claim->number, $message->retries_unknown ? OutdatedQuoteNotices::AGAIN : '', SpokenAmount::of($claim->outstanding, 'CZK'));
    }
}
