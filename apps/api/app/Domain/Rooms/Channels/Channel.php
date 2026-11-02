<?php

namespace App\Domain\Rooms\Channels;

use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Kanál zprávy (CONTEXT: Kanál): výloha, SMS, e-mail, telefon, sdílení. Každý kanál je
 * modul ve vlastní podsložce `Channels` registrovaný pod {@see RoomsServiceProvider::CHANNELS};
 * jádro místnosti se podle kanálu nevětví, jen se ho ptá.
 */
interface Channel extends Named
{
    /** Jméno v `room_messages.channel` a v událostech (`sms`). Nemění se. */
    public function name(): string;

    /**
     * Druh identifikátoru, kterým poskytovatel kanálu označí odesílatele (`phone` u SMS),
     * podle kterého se odesílatel páruje s člověkem. `null`, když kanál odesílatele
     * identifikátorem neoznačuje (výloha zná člověka z relace).
     */
    public function senderIdentifierType(): ?string;
}
