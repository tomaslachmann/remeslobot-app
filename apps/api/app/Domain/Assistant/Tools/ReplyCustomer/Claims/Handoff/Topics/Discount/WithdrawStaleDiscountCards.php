<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\Topics\Discount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Quotes\Events\QuoteSent;
use Illuminate\Support\Collection;

/**
 * Odešla nová verze nabídky a čekající karta slevy ({@see DiscountTopic}) má volby ze starší verze (#1537, story #47
 * UC-5): Bára ji stáhne, ať řemeslník nevolí z částek, které už neplatí. Na novou otázku zákazníka vznikne karta
 * s volbami z nové verze. Karta téže verze (i karta bez verze, ze které volby nejsou) čeká dál.
 *
 * Konzument logu: stažení má klíč události a karty, opakování nic nezdvojí; souběh s ťuknutím rozhodne podmíněný zápis
 * akce stažení. Stahuje Bára bez důvodu: zákazník ani řemeslník se o tom zprávou nedozví, karta jen zmizí.
 */
final readonly class WithdrawStaleDiscountCards implements Consumer
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'assistant.withdraw_stale_discount_cards';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $revision = $event->payload['revision_id'] ?? null;
        if (! $event->is(QuoteSent::class) || ! is_string($revision)) {
            return;
        }
        foreach ($this->pending($event->aggregateId, $revision) as $card) {
            $this->actions->run(Actor::assistant($event->companyId), new WithdrawProposal($card->id), "quote_sent:{$event->id}:withdraw:{$card->id}");
        }
    }

    /**
     * Čekající karty slevy nabídky `$quote` s volbami z jiné verze než `$revision` ve firmě z kontextu.
     *
     * @return Collection<int, Proposal>
     */
    private function pending(string $quote, string $revision): Collection
    {
        return Proposal::query()->where('type', QuestionType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->kind', HandoffContent::NAME)
            ->where('payload->topic_kind', DecisionTopic::DISCOUNT)
            ->where('payload->quote_id', strtolower($quote))
            ->whereNotNull('payload->quote_revision_id')
            ->where('payload->quote_revision_id', '<>', strtolower($revision))
            ->orderBy('created_at')->get()->toBase();
    }
}
