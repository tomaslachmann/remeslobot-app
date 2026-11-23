<?php

namespace App\Domain\Sms;

/**
 * Port pro odeslání SMS (#13). Skutečného operátora zavede #17; ve vývoji a v testech je
 * výchozí fake ({@see Fake\FakeSmsSender}), který nikam neposílá.
 */
interface SmsSender
{
    /**
     * TODO(#17): výjimka skutečného ovladače nesmí nést text SMS; u kódů (přihlášení, přijetí nabídky) je v něm kód.
     *
     * @param  string  $phone  číslo v E.164
     */
    public function send(string $phone, string $text): void;

    /**
     * Dojde zpráva příjemci? Krok, který bez doručené SMS nedává smysl (kód k přijetí nabídky v portálu), se bez ní
     * zákazníkovi nenabídne.
     */
    public function delivers(): bool;
}
