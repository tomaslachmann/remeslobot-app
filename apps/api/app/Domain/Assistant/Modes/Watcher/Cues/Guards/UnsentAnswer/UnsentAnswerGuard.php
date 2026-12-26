<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\UnsentAnswer;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Support\Time\NoHolidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Odpověď zákazníkovi z karty neodešla (#1819, zakladatel 25. 12. 2026, případ „řemeslník po ‚ne‘ mlčí“: „Po čase mu Bára
 * napíše, že to ještě ověřuje, a Hlídač řemeslníkovi připomene, že zákazník čeká bez odpovědi.“). Podnět z vyřízení takové
 * karty ({@see RelayedAnswers::answerNotSent()}) počká `assistant.cues.customer_step_minutes` od vyřízení, ať má řemeslník
 * čas říct, co dál, a pak ho vezme tah. Nezahodí se, ani když mezitím odpověď odešla: jestli zákazník ještě čeká, má
 * Hlídač ve složce (`customer_waiting`) a rozhodne sám.
 *
 * Čas se počítá od vyřízení karty, ne od `batched_at`: podnět, který napřed odčekal dávku stropu, dočká zbytek.
 *
 * V noci se Hlídač neptá ani řemeslníka (zakladatel 25. 12. 2026 k „ne“ ve 23:30: „Počkat na ráno (Doporučeno)“): podnět,
 * který dozrál nebo přišel na řadu v noci, počká na ráno. Hranice noci má jediné místo ({@see QuietHours::wall()}).
 */
final readonly class UnsentAnswerGuard implements CueGuard
{
    public function __construct(private EventLog $events, private RelayedAnswers $answers) {}

    public function name(): string
    {
        return 'unsent_answer';
    }

    public function kinds(): array
    {
        return [CueKind::Event];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        $event = $this->events->findById($cue->source_ref);
        $card = $event !== null && $event->is(ProposalSettled::class) ? Proposal::query()->find($event->aggregateId) : null;
        $ripe = $card?->settled_at?->addMinutes(Config::integer('assistant.cues.customer_step_minutes'));
        if ($card === null || $ripe === null) {
            return null;
        }
        $from = max($now, $ripe);
        $wakeAt = QuietHours::wall(Company::current())->nextOpening($from, new NoHolidays) ?? $from;

        return $now->lessThan($wakeAt) && $this->answers->answerNotSent($card) ? CueVerdict::postpone($wakeAt, $now) : null;
    }
}
