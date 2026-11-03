<?php

namespace App\Domain\Sms;

/**
 * Port pro odeslání SMS (#13). Skutečného operátora zavede #17; ve vývoji a v testech je
 * výchozí fake ({@see Fake\FakeSmsSender}), který nikam neposílá.
 */
interface SmsSender
{
    /**
     * @param  string  $phone  číslo v E.164
     */
    public function send(string $phone, string $text): void;
}
