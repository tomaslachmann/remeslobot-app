<?php

namespace App\Domain\Documents\Isdoc;

use LogicException;

/**
 * Text ze snímku pro ISDOC. `XMLWriter` escapuje `&<>"`, ale znaky, které XML 1.0 vůbec nedovoluje (řídicí znaky
 * kromě tabulátoru, LF a CR), zapíše beze změny a dokument pak není well-formed. Ty se proto vynechají. Jde
 * o strukturovanou sanitaci podle tříd znaků z produkce `Char` XML 1.0, ne o zpracování jazyka.
 */
final class IsdocText
{
    private const string NOT_XML_CHAR = '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u';

    public static function of(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        return preg_replace(self::NOT_XML_CHAR, '', (string) $value) ?? throw new LogicException('Text ve snímku není platné UTF-8.');
    }
}
