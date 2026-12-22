<?php

namespace App\Domain\Email\Inbound;

use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Pozná e-mail, který poslal stroj (nepřítomnost, potvrzení přijetí, hromadná pošta), jen podle strukturovaných hlaviček,
 * nikdy podle textu: `Auto-Submitted` jiné než `no` (RFC 3834, §5) nebo `Precedence` hromadné pošty a automatů. Společné
 * pro všechny poskytovatele; na takový e-mail Bára neodpovídá ({@see InboundEmail::toIncomingMessage()}).
 */
final class AutomaticEmail
{
    private const array AUTOMATIC_PRECEDENCE = ['auto_reply', 'bulk', 'junk', 'list'];

    /** @param  HeaderBag  $headers  hlavičky e-mailu, ne webhooku */
    public static function is(HeaderBag $headers): bool
    {
        return ! in_array(self::keyword($headers, 'Auto-Submitted'), ['', 'no'], true)
            || in_array(self::keyword($headers, 'Precedence'), self::AUTOMATIC_PRECEDENCE, true);
    }

    /** Hodnota hlavičky malými písmeny bez parametrů za středníkem; prázdná, když chybí. */
    private static function keyword(HeaderBag $headers, string $name): string
    {
        return strtolower(trim(explode(';', (string) $headers->get($name), 2)[0]));
    }
}
