<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Upomínka na fakturu jen pro testy dohody „nikdy nezahajuj“ (#260): šablona s tématem peněz, kterou zatím žádná
 * skutečná šablona nemá. Tvrzení nevyžaduje; registruje ji test.
 */
final readonly class InvoiceReminderTemplate extends MessageTemplate
{
    public const string NAME = 'test_invoice_reminder';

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
        return 'Připomínám nezaplacenou fakturu za podlahu.';
    }

    public function topic(): string
    {
        return MoneyArea::class;
    }
}
