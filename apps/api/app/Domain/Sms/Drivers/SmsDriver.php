<?php

namespace App\Domain\Sms\Drivers;

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Sms\SmsSender;
use App\Domain\Sms\SmsServiceProvider;
use App\Support\Registry\Named;

/**
 * Ovladač portu SMS (`fake`, `vonage`). Každý je modul v podsložce `Drivers` registrovaný pod
 * {@see SmsServiceProvider::DRIVERS}; vybírá se jménem v `sms.driver`.
 */
interface SmsDriver extends Named, SmsSender
{
    /**
     * Zdroj čísel parťáka, se kterým ovladač posílá: falešný ovladač smyšlená čísla, skutečný čísla
     * u poskytovatele. Podle vybraného ovladače se váže {@see AssistantNumbers}.
     *
     * @return class-string<AssistantNumbers>
     */
    public function assistantNumbers(): string;
}
