<?php

namespace App\Domain\Crystallization\Rules\Time;

use App\Domain\Crystallization\Rules\ValueRule;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Slots\SlotQuestion;
use App\Domain\Crystallization\Slots\SlotValue;

/**
 * Čas, jehož den nebo čas nejde přečíst (`day` mimo YYYY-MM-DD, `time` mimo HH:MM), je nejasný:
 * strict schéma tvar textu nehlídá, kontrolu dělá PHP po parsování (návrh §1.7).
 */
final readonly class UnreadableTimeRule implements ValueRule
{
    public function question(string $slot, SlotValue $value, ValueContext $context): ?SlotQuestion
    {
        if (! AppointmentTime::carries($value) || AppointmentTime::of($value) !== null) {
            return null;
        }

        return new SlotQuestion($slot, 'Na kdy přesně to mám dát?');
    }
}
