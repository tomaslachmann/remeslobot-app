<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Events\Consumer;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;

/**
 * Jediné místo, kde z události vzniká důvod k zamyšlení (ADR 0044): událost, kterou její typ označí
 * jako podnět ({@see Cueing}), založí podnět a pošle myslící tah nad subjektem. Každá událost budí
 * hned. Kolik podnětů vezme jeden tah a co s nimi, řeší tah, ne tohle místo.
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
        $type = $this->types->named($event->type);
        $subject = $type instanceof Cueing ? $type->cueSubject($event) : null;

        if ($subject === null) {
            return;
        }
        $result = $this->actions->run(Actor::system($event->companyId), new RecordCue(
            $subject->type,
            $subject->id,
            AssistantCue::KIND_EVENT,
            $event->id,
            $event->occurredAt->toIso8601ZuluString('microsecond'),
            (string) $event->localDate,
        ));

        if ($result->data['created'] === true) {
            dispatch(new RunAssistantTurn($event->companyId, $subject->type, $subject->id, AssistantMode::Watcher));
        }
    }
}
