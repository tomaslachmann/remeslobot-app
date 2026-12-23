<?php

namespace App\Domain\Proposals\Commands\OfferedTimeMessage;

use Carbon\CarbonImmutable;

/**
 * Port: zpráva s nabídnutým časem ověřená před odesláním (#1599). Řemeslník na kartě schválil text, ve kterém čas
 * doplnil kód; než odejde, musí čas držet termín zakázky, který na zákazníka místnosti čeká, a text složený
 * z tvrzení o tom termínu (`appointment`) musí být přesně ten z karty. Implementuje ho modul Assistant (tvrzení
 * a zástupná místa jsou jeho), ať Proposals nezávisí na tazích.
 */
interface OfferedTimeMessages
{
    /**
     * Proč zpráva neodejde, nebo `null`. `$draft` je text se zástupným místem času, `$text` text z karty.
     */
    public function refusal(string $companyId, string $roomId, string $jobId, CarbonImmutable $startsAt, string $draft, string $text): ?string;

    /**
     * Věta, dokdy zákazník podržený čas potvrdí (#231), pro zprávu, která odejde v `$sentAt`; `null`, když lhůta do té
     * doby uplyne.
     */
    public function deadlineSentence(string $companyId, string $jobId, CarbonImmutable $startsAt, CarbonImmutable $sentAt): ?string;
}
