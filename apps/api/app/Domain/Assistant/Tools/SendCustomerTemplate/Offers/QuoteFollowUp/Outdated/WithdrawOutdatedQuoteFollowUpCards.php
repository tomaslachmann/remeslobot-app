<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\Outdated;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated\WithdrawOutdatedReminderCards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Quotes\Events\QuoteAccepted;
use App\Domain\Quotes\Events\QuoteDeclined;
use App\Domain\Quotes\Events\QuoteEdited;
use App\Domain\Quotes\Events\QuoteSent;
use App\Domain\Quotes\Events\QuoteWithdrawn;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;

/**
 * Nabídka přestala čekat (přijatá, odmítnutá, stažená), řemeslník ji upravil nebo odešla její nová verze a čekající karta s jejím připomenutím
 * (#56) už nemá co poslat: stáhne se stejně jako karta připomínky faktury ({@see WithdrawOutdatedReminderCards}), podle
 * téhož pravidla ({@see TemplateDraft::outdatedCards()}). Důvod je „stáhl systém“ ({@see WithdrawProposal}); co se
 * s nabídkou stalo, má Bára ve svých podkladech z události nabídky.
 *
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí.
 */
final readonly class WithdrawOutdatedQuoteFollowUpCards implements Consumer
{
    /** Události, po kterých připomenutí na kartě nemusí platit. */
    private const array CHANGES = [QuoteAccepted::class, QuoteDeclined::class, QuoteWithdrawn::class, QuoteEdited::class, QuoteSent::class];

    public function __construct(private Actions $actions, private TemplateDraft $drafts) {}

    public function name(): string
    {
        return 'assistant.withdraw_outdated_quote_follow_up_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! array_any(self::CHANGES, fn (string $change): bool => $event->is($change))) {
            return;
        }
        foreach ($this->drafts->outdatedCards($event->companyId, [QuoteFollowUpTemplate::NAME], 'quote', $event->aggregateId) as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "quote_changed:{$event->id}:withdraw:{$card->id}");
        }
    }
}
