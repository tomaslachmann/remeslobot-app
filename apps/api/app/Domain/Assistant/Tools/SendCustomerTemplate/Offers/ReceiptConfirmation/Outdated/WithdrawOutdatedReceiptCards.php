<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\ReceiptConfirmation\Outdated;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\ReceiptConfirmationTemplate;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Rooms\Outbound\Events\MessageQueued;

/**
 * Řemeslník se k věci zákazníka ozval, nebo zákazník mezitím dostal odpověď, a čekající karta s potvrzením přijetí (#56) už
 * nemá co potvrdit: stáhne se podle téhož pravidla jako karty ostatních šablon ({@see TemplateDraft::outdatedCards()}).
 * Karta, kterou řemeslník nechal být, by jinak zastavila potvrzení další zprávy zákazníka ({@see TemplateGuards::CARD_WAITS}).
 *
 * Šablona tvrzení nemá, takže se ověří všechny její čekající karty firmy (v místnosti nejvýš jedna); platnou kartu
 * žádná událost nestáhne. Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí.
 */
final readonly class WithdrawOutdatedReceiptCards implements Consumer
{
    public function __construct(private Actions $actions, private TemplateDraft $drafts) {}

    public function name(): string
    {
        return 'assistant.withdraw_outdated_receipt_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalSettled::class) && ! $event->is(MessageQueued::class)) {
            return;
        }
        foreach ($this->drafts->outdatedCards($event->companyId, [ReceiptConfirmationTemplate::NAME]) as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "receipt_answered:{$event->id}:withdraw:{$card->id}");
        }
    }
}
