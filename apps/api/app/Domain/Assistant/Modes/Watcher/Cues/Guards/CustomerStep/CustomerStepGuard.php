<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Guards\CustomerStep;

use App\Domain\Actions\ActorKind;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueGuard;
use App\Domain\Assistant\Modes\Watcher\Cues\Guards\CueVerdict;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\WakesAtOnce;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;

/**
 * Vlastní krok Báry z tahu zákazníka Hlídače nebudí (#1200): co Bára právě udělala v rozhovoru se zákazníkem
 * (založila poptávku, podržela termín, předala), o tom řemeslník už dostal kartu nebo oznámení a Hlídač by
 * na týž termín položil druhou otázku (zkouška, scénář 11). Podnět z takové události nebudí hned, počká
 * `assistant.cues.customer_step_minutes` od svého vzniku ({@see CueVerdict::postpone()}) a pak ho vezme tah; nic se neztratí.
 * Čas se nepočítá od `batched_at`: podnět, který napřed odčekal noc (`NightGuard`) nebo dávku stropu, dočká zbytek.
 *
 * Časové podněty termínu (`appointment.hold_expiring`, `appointment.unconfirmed`) způsobil časovač, ne krok
 * tahu zákazníka, takže stráží projdou a budí hned: lhůtu, kterou hlídají, tahle stráž nezdrží. Událost, jejíž
 * typ řekne, že budí hned ({@see WakesAtOnce}, srážka dvou zákazníků #352), projde taky.
 *
 * Událost je vlastní krok tahu zákazníka, když ji způsobil příkaz s klíčem tahu režimu `customer`, nebo ji nese
 * tah zákazníka v payloadu (předání). Když tah jmenuje klíč nebo payload, rozhoduje jen jeho režim (krok Báry za
 * řemeslníka ani krok Hlídače se neodkládá). Jen vnořený příkaz bez klíče se pozná podle času: parťák bez uživatele
 * a nad místností běží nebo před chvílí doběhl tah zákazníka.
 */
final readonly class CustomerStepGuard implements CueGuard
{
    /** Tah zákazníka, který se naposledy zapsal před méně sekundami, platí za čerstvý. */
    private const int FRESH_SECONDS = 120;

    public function __construct(private EventLog $events, private EventTypes $types, private TurnOrigins $origins) {}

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
        $created = $cue->created_at;
        $wakeAt = $created->addMinutes(Config::integer('assistant.cues.customer_step_minutes'));
        if ($now->greaterThanOrEqualTo($wakeAt)) {
            return null;
        }
        $event = $this->events->findById($cue->source_ref);
        if ($event === null || $this->wakesAtOnce($event)) {
            return null;
        }

        return $this->isCustomerStep($event, $cue, $created)
            ? CueVerdict::postpone($wakeAt, $now)
            : null;
    }

    private function wakesAtOnce(StoredEvent $event): bool
    {
        $type = $this->types->named($event->type);

        return $type instanceof WakesAtOnce && $type->wakesAtOnce($event);
    }

    private function isCustomerStep(StoredEvent $event, AssistantCue $cue, CarbonImmutable $created): bool
    {
        $turnIds = $this->turnIds($event);
        if ($turnIds !== []) {
            // Tah je jmenovaný (klíč příkazu, payload): rozhoduje jen jeho režim, čas se nehádá.
            foreach ($turnIds as $turnId) {
                if ($this->origins->fromCustomer($turnId)) {
                    return true;
                }
            }

            return false;
        }

        // Záměrný okraj: vnořený příkaz Hlídače bez klíče do 120 s po tahu zákazníka se odloží také (jen se odloží,
        // nic se neztratí; hlídá to test). Vnořený příkaz nemá klíč: parťák bez uživatele (ne za řemeslníka), zatímco běží tah zákazníka.
        return $event->actorKind === ActorKind::Assistant->value && $event->actorId === null && $this->customerTurnIsFresh($cue, $created);
    }

    /**
     * Tahy, které událost jmenují: tah v payloadu (předání) a tah z idempotenčního klíče příkazu události
     * (`turn:{turn_id}:…`, {@see TurnKey::turnId()}); klíč je zapsaný už v okamžiku události.
     *
     * @return list<string>
     */
    private function turnIds(StoredEvent $event): array
    {
        $inPayload = $event->payload['turn_id'] ?? null;
        $key = InvocationKeys::of($event->causationId);
        $inKey = is_string($key) ? TurnKey::turnId($key) : null;

        return array_values(array_filter([is_string($inPayload) ? $inPayload : null, $inKey]));
    }

    /** Běžel při vzniku podnětu, nebo krátce předtím doběhl tah zákazníka v místnosti podnětu, resp. v místnosti zákazníka zakázky podnětu? */
    private function customerTurnIsFresh(AssistantCue $cue, CarbonImmutable $created): bool
    {
        $rooms = match ($cue->subject_type) {
            CueSubject::ROOM => [$cue->subject_id],
            CueSubject::JOB => array_filter([JobCustomerRoom::of($cue->subject_id)]),
            default => [],
        };

        return $rooms !== [] && TurnRecord::query()
            ->where('mode', AssistantMode::Customer->value)
            ->whereIn('subject_id', $rooms)
            ->where('updated_at', '>', $created->subSeconds(self::FRESH_SECONDS)->toIso8601ZuluString('microsecond'))
            ->exists();
    }
}
