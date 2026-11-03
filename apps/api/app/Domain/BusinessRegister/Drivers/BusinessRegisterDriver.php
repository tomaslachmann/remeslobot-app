<?php

namespace App\Domain\BusinessRegister\Drivers;

use App\Domain\BusinessRegister\BusinessRegister;
use App\Domain\BusinessRegister\BusinessRegisterServiceProvider;
use App\Support\Registry\Named;

/**
 * Ovladač portu registru (ARES, fake). Každý je modul v podsložce `Drivers` registrovaný pod
 * {@see BusinessRegisterServiceProvider::DRIVERS}; vybírá se jménem v `business_register.driver`.
 */
interface BusinessRegisterDriver extends BusinessRegister, Named {}
