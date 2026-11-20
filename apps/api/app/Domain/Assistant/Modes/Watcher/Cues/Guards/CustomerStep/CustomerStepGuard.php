<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CustomerStep;

use App\Domain\Actions\ActorKind;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\TurnOrigins;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Vlastní krok Báry z tahu zákazníka Hlídače nebudí (#1200): co Bára právě udělala v rozhovoru se zákazníkem
 * (založila poptávku, podržela termín, předala), o tom řemeslník už dostal kartu nebo oznámení a Hlídač by
 * na týž termín položil druhou otázku (zkouška, scénář 11). Podnět z takové události nebudí hned, počká
 * `assistant.cues.customer_step_minutes` ({@see CueVerdict::postpone()}) a pak ho vezme tah; nic se neztratí.
 *
 * Časové podněty termínu (`appointment.hold_expiring`, `appointment.unconfirmed`) způsobil časovač, ne krok
 * tahu zákazníka, takže stráží projdou a budí hned: lhůtu, kterou hlídají, tahle stráž nezdrží.
 *
 * Událost je vlastní krok tahu zákazníka, když ji způsobilo volání zapsané v krocích tahu režimu `customer`,
 * nebo ji nese tah v payloadu (předání), nebo ji parťák zapsal, zatímco nad touž místností (nebo místností
 * zákazníka zakázky) běží nebo před chvílí doběhl tah zákazníka: krok se do deníku zapíše až po události
 * a vnořený příkaz má vlastní záznam, takže jen podle deníku by konzument předběhl zápis.
 */
final readonly class CustomerStepGuard implements CueGuard
{
    /** Tah zákazníka, který se naposledy zapsal před méně sekundami, platí za čerstvý. */
    private const int FRESH_SECONDS = 120;

    public function __construct(private EventLog $events, private TurnOrigins $origins) {}

    public function name(): string
    {
        return 'customer_step';
    }

    public function kinds(): array
    {
        return [CueKind::Event];
    }

    public function verdict(AssistantCue $cue, CarbonImmutable $now): ?CueVerdict
    {
        // Podnět, který si odklad odčekal, projde: guard ho podruhé odkládat nesmí, jinak by nikdy nebyl na řadě.
        if ($cue->batched_at !== null) {
            return null;
        }
        $event = $this->events->findById($cue->source_ref);

        return $event !== null && $this->isCustomerStep($event, $cue, $now)
            ? CueVerdict::postpone($now->addMinutes(Config::integer('assistant.cues.customer_step_minutes')), $now)
            : null;
    }

    private function isCustomerStep(StoredEvent $event, AssistantCue $cue, CarbonImmutable $now): bool
    {
        foreach ($this->turnIds($event) as $turnId) {
            if ($this->origins->fromCustomer($turnId)) {
                return true;
            }
        }

        return $event->actorKind === ActorKind::Assistant->value && $this->customerTurnIsFresh($cue, $now);
    }

    /**
     * Tahy, které událost způsobily: tah v payloadu (předání) a tahy, v jejichž krocích je příkaz události.
     *
     * @return list<string>
     */
    private function turnIds(StoredEvent $event): array
    {
        $inPayload = $event->payload['turn_id'] ?? null;
        /** @var list<string> $inSteps */
        $inSteps = TurnStepRecord::query()->where('action_invocation_id', $event->causationId)->pluck('turn_id')->all();

        return [...(is_string($inPayload) ? [$inPayload] : []), ...$inSteps];
    }

    /** Běží, nebo právě doběhl tah zákazníka v místnosti podnětu či v místnosti zákazníka zakázky podnětu? */
    private function customerTurnIsFresh(AssistantCue $cue, CarbonImmutable $now): bool
    {
        $rooms = array_values(array_filter([$cue->subject_id, JobCustomerRoom::of($cue->subject_id)]));

        return TurnRecord::query()
            ->where('mode', AssistantMode::Customer->value)
            ->whereIn('subject_id', $rooms)
            ->where('updated_at', '>', $now->subSeconds(self::FRESH_SECONDS)->toIso8601ZuluString('microsecond'))
            ->exists();
    }
}
