<?php

namespace App\Domain\Documents\Messages\Reminder;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;

/**
 * První připomínka platby faktury zákazníkovi (#53, story #1516 UC-1 krok 4b): číslo faktury, zbývá, splatnost a VS
 * z tvrzení {@see InvoiceReminderClaim}, jinak pevný text (zakladatel 25. 11. 2026: „Schvaluji (Doporučeno)“). Slovo
 * „upomínka“ se zákazníkovi nikdy nenapíše. Kdy ji poslat, rozhoduje Bára (myšlení), kód jen skládá text. Podpis
 * nemá (review PR #509). Další připomínka je {@see InvoiceNextReminderTemplate}.
 */
final readonly class InvoiceReminderTemplate extends MessageTemplate
{
    public const string NAME = 'invoice_reminder';

    public function name(): string
    {
        return self::NAME;
    }

    public function requires(): array
    {
        return [InvoiceReminderClaim::class];
    }

    /**
     * Oblast zpráv (zakladatel 5. 11. 2026: „Zprávy (Recommended)“). Dohoda o samostatnosti ve zprávách pouští jen zprávy
     * vlastními slovy, ne šablony (zakladatel 14. 12. 2026), takže připomínka jde řemeslníkovi na kartu.
     *
     * @return class-string<TemplateArea>
     */
    public function area(): string
    {
        return MessagesArea::class;
    }

    /**
     * Je o penězích: téma pro dohodu „nikdy nezahajuj“ (#260), „tchánovi nikdy o penězích“ ji zastaví.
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
        return 'Posílám jen připomínku k faktuře '.self::invoice($claims->get(InvoiceReminderClaim::class))
            .'. Pokud už je zaplaceno, děkujeme a zprávu prosím neřešte.';
    }

    /** Údaje faktury, jak je nese každá připomínka: číslo, zbývá, splatnost a VS („2026000001 na 5 000 Kč se splatností …, VS …“). */
    public static function invoice(InvoiceReminderClaim $invoice): string
    {
        $due = SpokenTime::date(LocalDate::fromString($invoice->dueDate->format('Y-m-d')));
        $symbol = $invoice->variableSymbol === null ? '' : ", VS {$invoice->variableSymbol}";

        return "{$invoice->number} na ".SpokenAmount::of($invoice->outstanding)." se splatností {$due}{$symbol}";
    }
}
