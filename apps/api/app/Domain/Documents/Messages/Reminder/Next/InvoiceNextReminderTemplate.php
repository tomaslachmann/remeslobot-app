<?php

namespace App\Domain\Documents\Messages\Reminder\Next;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderClaim;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Další připomínka platby faktury zákazníkovi, po první ({@see InvoiceReminderTemplate}): stejné údaje (číslo faktury,
 * zbývá, splatnost, VS) a věta, kterou schválil zakladatel 25. 11. 2026 (#1521, doslova): „Prosíme o úhradu, případně
 * se ozvěte, kdyby bylo něco v nepořádku.“ Slovo „upomínka“ se zákazníkovi nikdy nenapíše. Vzniká tu kvůli kartě
 * o platbě (#1522; zakladatel 23. 12. 2026: „Připravit další připomínku na kartu“): po „Nezaplatil, připomeň“, když
 * první připomínka už odešla. Jde vždy řemeslníkovi na kartu, jako první. Podpis nemá.
 * TODO(#1521): po třetí připomínce už žádná šablona, Bára se zeptá na další krok.
 */
final readonly class InvoiceNextReminderTemplate extends MessageTemplate
{
    public const string NAME = 'invoice_next_reminder';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [InvoiceReminderClaim::class];
    }

    /**
     * Oblast zpráv jako u první připomínky: šablony dohoda o samostatnosti nepouští, takže jde na kartu (#1521 „druhá
     * se vždy zeptá“).
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    /**
     * Je o penězích: téma pro dohodu „nikdy nezahajuj“ (#260).
     *
     * @return class-string<TemplateArea>
     */
    public function topic(): string
    {
        return MoneyArea::class;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        // Pozdrav přidá až převzetí (#720).
        return 'Připomínám fakturu '.InvoiceReminderTemplate::invoice($claims->get(InvoiceReminderClaim::class))
            .'. Prosíme o úhradu, případně se ozvěte, kdyby bylo něco v nepořádku.';
    }
}
