<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use Carbon\CarbonImmutable;

/** Šablona s tvrzením jen pro testy (#215): pevný text a čas z tvrzení {@see VisitTime}, platí do něj. */
final readonly class VisitTemplate extends MessageTemplate
{
    public const string NAME = 'test_visit';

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

    public function requires(): array
    {
        return [VisitTime::class];
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Přijedeme '.$claims->get(VisitTime::class)->at->setTimezone('Europe/Prague')->format('j. n. \\v G:i').'.';
    }

    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return $claims->get(VisitTime::class)->at;
    }
}
