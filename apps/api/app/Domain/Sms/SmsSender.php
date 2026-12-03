<?php

namespace App\Domain\Sms;

/**
 * Port pro odeslání SMS (#13, #243): jeden pro zprávy místnosti i kódy (přihlášení, přijetí nabídky).
 * Ovladač vybírá `sms.driver` z registru; výchozí je fake ({@see Drivers\Fake\FakeSmsSender}), který nikam
 * neposílá, skutečný je Vonage ({@see Drivers\Vonage\VonageSmsSender}).
 *
 * Ovladač nehází výjimku kvůli odpovědi poskytovatele ani výpadku spojení: vrátí výsledek. Text SMS, číslo
 * příjemce ani klíč poskytovatele nesmí být ve výjimce ani v logu (u kódů je v textu kód).
 */
interface SmsSender
{
    public function send(SmsMessage $message): SmsResult;

    /**
     * Dojde zpráva příjemci? Krok, který bez doručené SMS nedává smysl (kód k přijetí nabídky v portálu), se bez ní
     * zákazníkovi nenabídne.
     */
    public function delivers(): bool;
}
