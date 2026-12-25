<?php

namespace App\Domain\Assistant\Tools\DiscountQuote;

use App\Domain\Actions\Action;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;

/**
 * Čekající otázka zákazníka na slevu, na kterou řemeslník odpověděl slevou řečenou větou (`discount_quote`). Najde ji kód
 * podle údajů karty, ne model: téma sleva, tatáž nabídka (nebo žádná), zákazník té nabídky a vznik dřív, než to řemeslník
 * napsal. Zapíše se na ni jeho věta bez předání zákazníkovi: slevu mu doručí nabídka (`RelayedAnswers::sentByCard()`),
 * stejně jako po ťuknutí na volbu.
 */
final readonly class AskedDiscount
{
    public function __construct(private Proposals $proposals, private ProposalTypes $types, private RelayedAnswers $relayed, private CustomerFollowUp $followUp) {}

    /** Otázka na slevu z nabídky `$quote`, která na řemeslníka tahu čekala, když to v `$at` napsal; jinak `null`. */
    public function waiting(ToolRun $run, Quote $quote, CarbonImmutable $at): ?Proposal
    {
        return CompanyContext::run($run->turn->companyId, fn (): ?Proposal => UserContext::run($run->actor()->id ?? '', function () use ($quote, $at): ?Proposal {
            $customer = Job::query()->find($quote->job_id)?->customer_person_id;

            return $this->proposals->open()->where('payload->'.DecisionTopic::FIELD, DecisionTopic::DISCOUNT)
                ->where('created_at', '<=', $at->utc()->format('Y-m-d H:i:s.uP'))
                ->orderByDesc('created_at')->orderByDesc('id')->get()
                ->first(function (Proposal $card) use ($quote, $customer): bool {
                    $room = $this->followUp->room($card);

                    return in_array($card->payload['quote_id'] ?? null, [null, $quote->id], true)
                        && $customer !== null && $room !== null && RoomCustomer::of($room) === $customer
                        && $this->relayed->fromCustomerTurn($card);
                });
        }));
    }

    /**
     * Zápis jeho věty na otázku `$card` tak, jak se ta karta větou vyřizuje; zákazníkovi se nic neslibuje.
     *
     * @param  array{messages: string, entry_id: string, at: CarbonImmutable}  $heard
     */
    public function answer(Proposal $card, string $said, array $heard): Action
    {
        $type = $this->types->find($card->type);

        return $type instanceof ClosableInConversationType && $type->closesInConversation($card->payload)
            ? new AnswerInConversation($card->id, $said, message: $heard['messages'], entryId: $heard['entry_id'])
            : new AnswerCardBySentence($card->id, null, $said, $heard['messages'], entryId: $heard['entry_id']);
    }
}
