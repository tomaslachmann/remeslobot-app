<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;

/**
 * Termín skončil nebo se změnil a čekající karta se zprávou o něm (připomenutí, „pořád ověřuju“, omluva…) už nemá co
 * poslat (#56, review #2418 S3): stáhne se podle téhož pravidla jako karta faktury a nabídky
 * ({@see TemplateDraft::outdatedCards()}). Karta, kterou řemeslník nechal být, by jinak zastavila tutéž zprávu
 * k dalšímu termínu zákazníka ({@see TemplateGuards::CARD_WAITS}). Důvod je „stáhl systém“ ({@see WithdrawProposal}).
 *
 * Šablony ani události se nevyjmenovávají: rozhoduje, že nabídka mluví o termínu (`claimKinds()`) a že událost patří
 * termínu; platnou kartu žádná událost nestáhne. Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí.
 */
final readonly class WithdrawOutdatedAppointmentCards implements Consumer
{
    private const string CLAIM = 'appointment';

    public function __construct(private Actions $actions, private TemplateDraft $drafts, private TemplateOffers $offers) {}

    public function name(): string
    {
        return 'assistant.withdraw_outdated_appointment_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if ($event->aggregateType !== Appointment::AGGREGATE) {
            return;
        }
        $about = array_filter($this->offers->all(), fn (TemplateOffer $offer): bool => in_array(self::CLAIM, $offer->claimKinds(), true));
        $templates = array_values(array_map(fn (TemplateOffer $offer): string => $offer->name(), $about));
        foreach ($this->drafts->outdatedCards($event->companyId, $templates, self::CLAIM, $event->aggregateId) as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "appointment_changed:{$event->id}:withdraw:{$card->id}");
        }
    }
}
