<?php

namespace App\Domain\Sms;

use Illuminate\Support\Facades\Config;

/** Jedna SMS pro port {@see SmsSender}: kdo ji posílá, komu, text a reference pokusu. */
final readonly class SmsMessage
{
    public function __construct(
        /** Odesílatel: číslo v E.164 (číslo parťáka firmy), nebo textový odesílatel (`sms.code_sender`). */
        public string $from,
        /** Příjemce v E.164. */
        public string $to,
        /** Text, jak je, s diakritikou; kódování volí poskytovatel (rozhodnutí zakladatele 12. 11. 2026). */
        public string $text,
        /** Reference pokusu u poskytovatele; podle ní se páruje doručenka (`DeliveryReceipts`, #1034). `null` = bez reference. */
        public ?string $reference = null,
    ) {}

    /**
     * SMS s kódem: odesílatel je textový z konfigurace (`sms.code_sender`, rozhodnutí zakladatele 12. 11. 2026:
     * „Odesílatel „Remeslobot““), ne číslo parťáka. Na kód se neodpovídá.
     */
    public static function code(string $to, string $text): self
    {
        return new self(Config::string('sms.code_sender'), $to, $text);
    }
}
