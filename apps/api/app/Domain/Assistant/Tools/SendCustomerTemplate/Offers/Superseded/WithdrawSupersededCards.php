<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\Superseded;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AskedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\TemplateOffers;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Rooms\Outbound\Events\MessageStatusChanged;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva o záznamu odešla a karta s připomínkou téhož záznamu (faktura #2479, nabídka #2522), která vznikla dřív, už nemá
 * co poslat: stáhne se, ať u řemeslníka nečeká na zbytečné rozhodnutí. O kterém záznamu zpráva je, ví modul nabídky
 * ({@see AskedOffer::sentAbout()}); jestli karta neplatí, říká totéž pravidlo jako při schválení
 * ({@see TemplateDraft::outdatedCards()}). Záznam se nezměnil, důvod je proto „stáhl systém“ ({@see WithdrawProposal}).
 *
 * Až po odeslání, ne po zařazení: zprávu ve frontě může řemeslník vrátit nebo ji něco zastaví, a karta pak zase platí.
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí.
 */
final readonly class WithdrawSupersededCards implements Consumer
{
    public function __construct(private Actions $actions, private TemplateOffers $offers, private TemplateDraft $drafts) {}

    /** Jméno drží pozici v logu, proto zůstává z doby, kdy konzument znal jen připomínky faktur (#2479). */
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
        $message = RoomMessage::query()->find($event->aggregateId, ['id', 'idempotency_key']);
        if ($message === null) {
            return;
        }
        foreach ($this->offers->all() as $offer) {
            $record = $offer instanceof AskedOffer ? $offer->sentAbout($message) : null;
            if ($record === null) {
                continue;
            }
            foreach ($this->drafts->outdatedCards($event->companyId, [$offer->name()], $offer->claimKinds()[0], $record) as $card) {
                $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "message_sent:{$event->id}:withdraw:{$card->id}");
            }
        }
    }
}
