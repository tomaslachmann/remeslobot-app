<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\MessageTemplate;

/**
 * Šablona zahajované zprávy jen pro testy (urgence Hlídače přibude s #53): mluví za
 * řemeslníka, takže v režimu „mluvím jen já“ neodejde.
 */
final readonly class ReminderTemplate extends MessageTemplate
{
    public function name(): string
    {
        return 'test_reminder';
    }

    public function render(AssistantPersona $persona): string
    {
        return 'Připomínám nabídku na podlahu.';
    }
}
