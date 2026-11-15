<?php

namespace App\Domain\Assistant\FollowUp\LeftWaiting;

use App\Domain\Actions\Actor;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\Log;

/**
 * Bára zákazníkovi v tahu slíbila odpověď (karta s odpovědí, „ověřím to a ozvu se“, #630) nebo termín
 * (podržení, #345), a řemeslník to po vyřízení karty nedal: zákazník dostane šablonu „ozve se vám sám“
 * ({@see PrincipalWillReplyTemplate}; #1072, #1073). Kdy zákazník zůstal čekat, říká druh návrhu
 * ({@see CustomerLeftWaitingType}); podle druhu se tu nevětví. Jen karty z tahu `customer`: karty z tahu
 * řemeslníka a karty bez tahu nic zákazníkovi neslíbily.
 *
 * Zákazník teď nepsal, takže zprávu zahajuje parťák (`initiated_by = assistant`) jako potvrzení termínu
 * (#673): tiché hodiny, strop i přeověření platí a v noci počká na ráno (zakladatel 14. 11. 2026: „Počkat na
 * ráno (Recommended)“). Jde do místnosti, kde je zákazník teď, kanálem jeho poslední zprávy. Klíč je z ID
 * návrhu, takže opakované zpracování druhou zprávu nepošle. Když ji odchozí zprávy hned odmítnou, Bára to
 * řekne řemeslníkovi ({@see UnsentWillReply}). Zákazník, který ke kartě dostal šablonu předání, ji
 * nedostane ({@see self::handedOver()}).
 *
 * TODO(#1047): karta z hovoru (`phone`) šablonu nepošle, tah hovoru za zákazníka nemluví ({@see TurnOrigins::fromCustomer()}).
 *
 * Začíná od nasazení: starším vyřízeným kartám šablona nepatří.
 */
final readonly class CustomerLeftWaiting implements Consumer
{
    public function __construct(
        private ProposalTypes $types,
        private TurnOrigins $origins,
        private CustomerFollowUp $followUps,
        private CustomerOutbox $outbox,
        private MessageTemplates $templates,
        private UnsentWillReply $unsent,
    ) {}

    public function name(): string
    {
        return 'assistant.customer_left_waiting';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(ProposalSettled::class)) {
            return;
        }
        $proposal = Proposal::query()->find($event->aggregateId);
        $room = $proposal !== null && $this->leftWaiting($proposal) ? $this->followUps->room($proposal) : null;

        if ($proposal === null || $room === null || self::handedOver($proposal)) {
            return;
        }
        $key = self::key($proposal->id);

        // Text skládá persona a zastupovaný člen (#1061): zprávu pod klíčem znovu neposílá, i kdyby vyšla jinak.
        if ($this->outbox->hasMessage([$key])) {
            return;
        }
        $sent = $this->outbox->send(Actor::assistant($event->companyId), $room, $this->templates->render(PrincipalWillReplyTemplate::NAME), InitiatedBy::Assistant, $key);

        if (! $sent->ok()) {
            Log::warning('Odchozí zprávy odmítly šablonu „ozve se vám sám“, řemeslník dostane zprávu.', ['proposal_id' => $proposal->id, 'code' => $sent->data['code'] ?? null, 'reason' => $sent->reason]);
            $this->unsent->tell($event->companyId, $proposal, $room);
        }
    }

    /** Klíč šablony ke kartě `$proposalId`: jedna zpráva na kartu. */
    public static function key(string $proposalId): string
    {
        return "proposal:{$proposalId}:principal_will_reply";
    }

    /**
     * Dostal zákazník pod klíčem téže karty šablonu předání ({@see TurnKey::pending()}; v režimu „mluvím jen já“,
     * #1071)? Pak už ví, že se mu řemeslník ozve sám, stejně jako po stažení Bárou. Rozhoduje, co opravdu
     * odešlo, ne dnešní režim: řemeslník ho mohl mezitím přepnout (rozhodnutí orchestrátora 15. 11. 2026).
     * Stažená nebo nedoručená šablona předání se nepočítá.
     */
    private static function handedOver(Proposal $proposal): bool
    {
        return RoomMessage::query()->where('idempotency_key', TurnKey::pending($proposal->idempotency_key))
            ->where('direction', MessageDirection::Outbound)->where('template', HandoffTemplate::NAME)
            ->whereNotIn('status', [OutboundStatus::Withdrawn, OutboundStatus::Failed])->exists();
    }

    /** Nechalo vyřízení zákazníka čekat a slíbila mu to Bára v tahu se zákazníkem? */
    private function leftWaiting(Proposal $proposal): bool
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof CustomerLeftWaitingType && $type->leavesCustomerWaiting($proposal)
            && $proposal->turn_id !== null && $this->origins->fromCustomer($proposal->turn_id);
    }
}
