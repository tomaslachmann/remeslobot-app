<?php

namespace App\Domain\Users\SignIn;

use App\Support\Network\ClientAddress;

/**
 * Odkud pokus o přihlášení přišel: adresa klienta (IPv6 jen /64) a volitelně ID zařízení
 * z aplikace. Zámky špatných kódů platí pro číslo + adresu a číslo + zařízení (#13).
 */
final readonly class SignInOrigin
{
    public string $address;

    public function __construct(?string $ip, public ?string $deviceId = null)
    {
        $this->address = ClientAddress::key($ip);
    }
}
