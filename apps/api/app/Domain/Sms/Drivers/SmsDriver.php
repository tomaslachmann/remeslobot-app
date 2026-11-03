<?php

namespace App\Domain\Sms\Drivers;

use App\Domain\Sms\SmsSender;
use App\Domain\Sms\SmsServiceProvider;
use App\Support\Registry\Named;

/**
 * Ovladač portu SMS (fake, později operátor z #17). Každý je modul v podsložce `Drivers`
 * registrovaný pod {@see SmsServiceProvider::DRIVERS}; vybírá se jménem v `sms.driver`.
 */
interface SmsDriver extends Named, SmsSender {}
