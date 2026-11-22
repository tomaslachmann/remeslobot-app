<?php

namespace App\Http\Input;

use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use Illuminate\Support\Facades\Validator;

/**
 * Text zprávy zákazníka z formuláře mimo aplikaci (výloha, portál): jedna kontrola pro oba vstupy.
 */
final class CustomerMessageText
{
    /** Nejvíc znaků textu, i pro `maxlength` formuláře. */
    public const int MAX_LENGTH = WriteRoomMessageRequest::MAX_TEXT;

    /**
     * Neprázdný, nejvýš {@see self::MAX_LENGTH} znaků, bez znaku NUL a v platném UTF-8.
     * Neplatné UTF-8 by spadlo až v databázi (500, #920).
     *
     * @phpstan-assert-if-true string $text
     */
    public static function valid(mixed $text): bool
    {
        return is_string($text)
            && ! str_contains($text, "\0")
            && mb_check_encoding($text, 'UTF-8')
            && Validator::make(['text' => $text], ['text' => ['required', 'max:'.self::MAX_LENGTH]])->passes();
    }
}
