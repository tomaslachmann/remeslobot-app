<?php

namespace App\Domain\Actions;

use App\Domain\Events\StoredEvent;

/**
 * Úkon, který člen firmy udělal sám přímo v aplikaci (#2196, #2497). Říká to událost, druh události se nerozlišuje. Schválená
 * karta běží také za řemeslníka, ale pod stropem verdiktu ({@see StoredEvent::$direct}), a parťák, který jedná za něj, je
 * jiný aktér ({@see Actor::assistantFor()}).
 */
final class TradesmanInApp
{
    /** Kdo událost takhle způsobil; `null`, když ji způsobil kdokoli jiný. */
    public static function of(StoredEvent $event): ?string
    {
        return $event->direct && $event->actorKind === ActorKind::Tradesman->value ? $event->actorId : null;
    }
}
