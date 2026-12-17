<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Zahajovaná šablona s tématem peněz jen pro testy dohody „nikdy nezahajuj“ (#260): bez tvrzení, takže test
 * nepotřebuje vystavenou fakturu jako skutečná připomínka platby (`Documents\Messages\Reminder`, #53). Registruje ji test.
 */
final readonly class MoneyTopicTemplate extends MessageTemplate
{
    public const string NAME = 'test_money_topic';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Oblast zpráv jako skutečná připomínka platby; téma peněz říká `topic()`.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Připomínám nezaplacenou fakturu za podlahu.';
    }

    public function topic(): string
    {
        return MoneyArea::class;
    }
}
