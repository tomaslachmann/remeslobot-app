<?php

namespace App\Domain\Assistant\Modes\Customer\Channels\Sms;

use App\Domain\Assistant\Modes\Customer\Channels\ChannelInstructions;

/**
 * Pokyny pro odpověď SMS (#1036; rozhodnutí zakladatele 12. 11. 2026: „Ponechat diakritiku“, délka „Pokyn v promptu
 * a měřit“): prostý text, jedna zpráva, krátce, protože SMS se platí po částech. Konkrétní cílová délka v pokynu
 * není a kód délku neomezuje; délka a cena se měří (#1035).
 */
final readonly class SmsInstructions implements ChannelInstructions
{
    public function name(): string
    {
        return 'sms';
    }

    public function instructions(): string
    {
        return (string) file_get_contents(__DIR__.'/instructions.md');
    }
}
