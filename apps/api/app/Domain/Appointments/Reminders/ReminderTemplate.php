<?php

namespace App\Domain\Appointments\Reminders;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\MessageTemplate;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use IntlDateFormatter;

/**
 * Šablona připomínky termínu, který čeká na zákazníka (CONTEXT: Šablona zprávy): pevný text
 * z kódu, čas termínu vypíše ICU v češtině a v pásmu firmy („úterý 10. 11. v 10:00“).
 */
final readonly class ReminderTemplate implements MessageTemplate
{
    public const string NAME = 'appointment_reminder';

    public function __construct(
        private TimeRange $during,
        private Timezone $timezone,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function render(AssistantPersona $persona): string
    {
        $formatter = new IntlDateFormatter('cs_CZ', IntlDateFormatter::NONE, IntlDateFormatter::NONE, $this->timezone->name, null, "EEEE d. M. 'v' H:mm");

        return "Dobrý den, připomínám nabídnutý termín {$formatter->format($this->during->start->toDateTimeImmutable())}. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.";
    }
}
