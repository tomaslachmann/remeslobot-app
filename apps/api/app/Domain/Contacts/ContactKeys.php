<?php

namespace App\Domain\Contacts;

use App\Support\Tenancy\CompanyContext;
use LogicException;

/** HMAC-SHA256: klíč je binární, v kontraktu se předává jako 64 malých hex znaků. */
final class ContactKeys
{
    /** Jen pro serverové porovnání a výmaz, nikdy pro vrácení cizího klíče přes HTTP. */
    public function forUser(string $userId): string
    {
        $secret = config('contacts.master_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            throw new LogicException('CONTACTS_MASTER_SECRET musí obsahovat alespoň 32 náhodných bajtů.');
        }

        // Oddělený účel a jednoznačně oddělená UUID. Hlavní tajemství server neopustí.
        // TODO(#236): rotace a verze klíčů nejsou v rozsahu pilotu.
        return hash_hmac('sha256', 'remeslobot:contacts:v1:'.CompanyContext::active().':'.strtolower($userId), $secret, true);
    }
}
