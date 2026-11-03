<?php

namespace App\Support\Network;

/**
 * Klíč klienta pro limity a zámky podle adresy: IPv4 celá, IPv6 jen síť /64. Jeden
 * stroj má běžně celou /64, takže po jednotlivých IPv6 adresách by šel limit obejít.
 * IPv4 mapovaná v IPv6 (`::ffff:a.b.c.d`, dual-stack server) je klíčem svá IPv4.
 */
final class ClientAddress
{
    private const string IPV4_MAPPED_PREFIX = "\0\0\0\0\0\0\0\0\0\0\xff\xff";

    public static function key(?string $ip): string
    {
        $binary = $ip === null ? false : @inet_pton($ip);
        if ($binary === false) {
            return 'unknown';
        }
        if (strlen($binary) === 16 && str_starts_with($binary, self::IPV4_MAPPED_PREFIX)) {
            $binary = substr($binary, 12);
        }
        if (strlen($binary) === 4) {
            return (string) inet_ntop($binary);
        }

        return (string) inet_ntop(substr($binary, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
