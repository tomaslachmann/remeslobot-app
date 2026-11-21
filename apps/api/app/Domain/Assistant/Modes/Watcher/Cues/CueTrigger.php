<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\WakeCue;
use App\Domain\Events\Consumer;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventTypes;
use App\Domain\Events\PreparesCue;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Jediné místo, kde z události vzniká důvod k zamyšlení (ADR 0044): událost, kterou její typ označí
 * jako podnět ({@see Cueing}), založí podnět a pošle myslící tah nad subjektem. Každá událost budí
 * hned, jen stráže ({@see Guards\CueGuards}) ho nad stropem pošlou později. Kolik podnětů vezme jeden
 * tah, řeší tah ({@see Actions\TakeCues}), ne tohle místo; job navíc tah nezaloží.
 *
 * Job jde do fronty v transakci konzumenta, stejně jako u místnosti (fronta `database` je na
 * stejném spojení): podnět, kurzor i job se zapíšou spolu, nebo vůbec. Opakování téže události
 * druhý podnět ani druhý job nezaloží.
 */
final readonly class CueTrigger implements Consumer
{
    public function __construct(
        private EventTypes $types,
        private Actions $actions,
        /** @var iterable<PreparesCue> */
        private iterable $preparations = [],
    ) {}

    public function name(): string
    {
        return 'assistant.cues';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        // Dřív než podnět a probuzení tahu: tah, který ho vezme, už najde, co z události plyne (#228).
        foreach ($this->preparations as $preparation) {
            $preparation->prepare($event);
        }
        $type = $this->types->named($event->type);
        $subject = $type instanceof Cueing ? $type->cueSubject($event) : null;

        if ($subject === null) {
            return;
        }
        $result = $this->actions->run(Actor::system($event->companyId), new RecordCue(
            $subject->type,
            $subject->id,
            CueKind::Event,
            $event->id,
            $event->occurredAt->toIso8601ZuluString('microsecond'),
            (string) $event->localDate,
        ));

        $cueId = $result->data['cue_id'] ?? null;
        if ($result->data['wake'] === true && is_string($cueId)) {
            $this->actions->run(Actor::system($event->companyId), new WakeCue($cueId, immediate: true));
        }
    }
}
