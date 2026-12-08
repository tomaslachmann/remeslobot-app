<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Šablona zahajované zprávy jen pro testy (urgence Hlídače přibude s #53): mluví za
 * řemeslníka, takže v režimu „mluvím jen já“ neodejde. Tvrzení nevyžaduje.
 */
final readonly class ReminderTemplate extends MessageTemplate
{
    public const string NAME = 'test_reminder';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Oblast zpráv výslovně (#1613): stejné zařazení jako dřív, kdy ho dávala výchozí hodnota `MessageTemplate::area()`.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Připomínám nabídku na podlahu.';
    }
}
