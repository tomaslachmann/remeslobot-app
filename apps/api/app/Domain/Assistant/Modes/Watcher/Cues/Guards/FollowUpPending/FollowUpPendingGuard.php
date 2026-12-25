<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\FollowUpPending;

use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Myšlení po odpovědi na předanou otázku od zákazníka (#1218) až po navazujícím tahu, který ji zákazníkovi předá
 * (rozhodnutí orchestrátora 22. 11. 2026: pořadí zaručí kód, ne pokyn pro model). Když myšlení předběhlo navazující
 * tah, bralo zprávu zákazníka jako nevyřízenou a ptalo se řemeslníka podruhé (živá sonda v PR #1375).
 *
 * Podnět z `proposal.settled` s odpovědí na kartu, jejíž odpověď se zákazníkovi předává ({@see RelayedAnswers::toCustomer()})
 * a nenese ji karta z jejího provedení ({@see RelayedAnswers::sentByCard()}, #1819: pak navazující tah nevznikne a není na
 * co čekat; že zákazníkovi zpráva čeká, řekne myšlení `write_customer`), nepustí, dokud navazující tah k té kartě neskončí ({@see TurnFollowUps::ended()}, jakkoli: i bez zprávy nebo
 * selháním). Odkládá ho po minutě ({@see CueVerdict::postpone()}, budí plánovač) a znovu se ptá; `batched_at` ho tu
 * nezastaví, odklad se opakuje. Když navazující tah do `assistant.cues.follow_up_wait_minutes` od vyřízení karty
 * nevznikne ani neskončí (překážka, `UnrelayedAnswer`, nebo job čeká na cizí tah), podnět pustí: odpověď se neztratí.
 * Odpověď na otázku myšlení ani jiný podnět se jí netýká. V registru stojí až za stropy: nad stropem podnět
 * nejdřív odčeká dávku a teprve po ní ho stráž posoudí (strop počítá od vyřízení karty, ne od `batched_at`).
 */
final readonly class FollowUpPendingGuard implements CueGuard
{
    public function __construct(private EventLog $events, private RelayedAnswers $relayed, private TurnFollowUps $followUps) {}

    public function name(): string
    {
        return 'follow_up_pending';
    }

    public function kinds(): array
    {
        return [CueKind::Event];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $event = $this->events->findById($cue->source_ref);
        if ($event === null || ! $event->is(ProposalSettled::class) || ($event->payload['outcome'] ?? null) !== SettlementOutcome::Answered->value) {
            return null;
        }
        $card = Proposal::query()->find($event->aggregateId);
        $waiting = $card?->settled_at !== null && $this->relayed->toCustomer($card) && ! $this->relayed->sentByCard($card) && ! $this->followUps->ended($cue->company_id, $card->id)
            && $now->lessThan($card->settled_at->addMinutes(Config::integer('assistant.cues.follow_up_wait_minutes')));

        return $waiting ? CueVerdict::postpone($now->addMinute(), $now) : null;
    }
}
