<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Kanál zprávy (CONTEXT: Kanál): výloha, SMS, e-mail, telefon, sdílení, portál. Každý kanál je
 * modul ve vlastní podsložce `Channels` registrovaný pod {@see RoomsServiceProvider::CHANNELS};
 * jádro místnosti se podle kanálu nevětví, jen se ho ptá. Jméno je v `room_messages.channel`
 * a v událostech (`sms`).
 */
interface Channel extends Named
{
    /**
     * Druh identifikátoru, kterým poskytovatel kanálu označí odesílatele (`phone` u SMS),
     * podle kterého se odesílatel páruje s člověkem. `null`, když kanál odesílatele
     * identifikátorem neoznačuje (výloha zná člověka z relace).
     */
    public function senderIdentifierType(): ?string;

    /**
     * Kanál, kterým jde psaná odpověď parťáka na zprávu z tohoto kanálu. Většinou týž; na hovor
     * se odpovídá SMS na číslo volajícího (ADR 0036). Vybírá ho jen hranice odchozích zpráv.
     */
    public function replyVia(): string;

    /**
     * Má odchozí zpráva tímto kanálem okno na vrácení (ADR 0038, 0041)? Mail a SMS ano, živý
     * chat ve výloze a hovor ne: zákazník čeká odpověď hned. Délku okna určuje jádro.
     */
    public function undoable(): bool;

    /**
     * Kolik hodin od konce okna na vrácení smí zpráva tímto kanálem čekat ve frontě, než ji dispečer sám
     * neodešle a zeptá se řemeslníka („Poslat i tak?“); `null` = bez omezení.
     */
    public function maxQueueHours(): ?int;

    /**
     * Říká se odpověď parťáka v rozhovoru na vstup z tohoto kanálu přímo v něm (hovor)? Pak ji
     * neposílá hranice odchozích zpráv psaně: šablonu tahu odmítne (`spoken_in_call`) a řekne ji
     * modul hovoru (#45). Schválená psaná odpověď jde dál kanálem {@see replyVia()} (ADR 0036).
     */
    public function spokenReplies(): bool;

    /**
     * Jak kanál říct ve větě o odeslání zprávy („… a poslat ji zákazníkovi SMS?“, „Odkaz na ni odchází zákazníkovi
     * do výlohy.“, #277): česká slova pro řemeslníka i model, ne jméno kanálu.
     */
    public function viaWords(): string;
}
