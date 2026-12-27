<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\HeldOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Messages\Reminder\ReminderMessageKey;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Připomínka faktury odešla a jiná karta s připomínkou téže faktury, která vznikla dřív, už nemá co poslat
 * ({@see HeldOffer::supersededSince()}, #2479): stáhne se, ať u řemeslníka nečeká na zbytečné rozhodnutí. Platí totéž
 * pravidlo jako při schválení karty ({@see TemplateDraft::outdatedCards()}). Faktura se nezměnila, důvod je proto „stáhl
 * systém“ ({@see WithdrawProposal}) jako u karty připomenutí nabídky.
 *
 * Až po odeslání, ne po zařazení: zprávu ve frontě může řemeslník vrátit nebo ji něco zastaví, a karta pak zase platí.
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí.
 */
final readonly class WithdrawSupersededReminderCards implements Consumer
{
    public function __construct(private Actions $actions, private TemplateDraft $drafts) {}

    public function name(): string
    {
        return 'assistant.withdraw_superseded_reminder_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(MessageStatusChanged::class) || $event->payload['status'] !== OutboundStatus::Sent->value) {
            return;
        }
        $invoice = ReminderMessageKey::documentId((string) RoomMessage::query()->find($event->aggregateId, ['idempotency_key'])?->idempotency_key);
        if ($invoice === null) {
            return;
        }
        foreach ($this->drafts->outdatedCards($event->companyId, [InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME], 'invoice', $invoice) as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "reminder_sent:{$event->id}:withdraw:{$card->id}");
        }
    }
}
