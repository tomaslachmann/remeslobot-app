<?php

namespace App\Domain\Appointments\Limits\AssistantNeverConfirms;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\HardLimit;
use App\Domain\Appointments\Actions\ConfirmAppointment;

/**
 * Pevná hranice (datový model §9.1): parťák nikdy nepřevede termín do domluveného. Potvrzuje
 * řemeslník a zákazník, každý za sebe.
 */
final readonly class AssistantNeverConfirms implements HardLimit
{
    public function check(Actor $actor, Action $action): ?string
    {
        return $actor->kind === ActorKind::Assistant && $action instanceof ConfirmAppointment
            ? 'Termín potvrzuje řemeslník a zákazník, parťák nikdy.'
            : null;
    }
}
