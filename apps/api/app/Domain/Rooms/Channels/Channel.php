<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Kanál zprávy (CONTEXT: Kanál): výloha, SMS, e-mail, telefon, sdílení. Každý kanál je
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
}
