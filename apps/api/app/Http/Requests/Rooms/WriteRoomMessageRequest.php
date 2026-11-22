<?php

namespace App\Http\Requests\Rooms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Validator;

/**
 * „Píšu sám“ (#180): text, který řemeslník zákazníkovi napsal, beze změny, kanál, který
 * vybral z nabídky místnosti (bez něj výchozí), a volba „Ráno v …“ (#465). Kanál mimo nabídku
 * odmítne doména.
 */
final class WriteRoomMessageRequest extends FormRequest
{
    /** Jméno routy „Píšu sám“. */
    public const string ROUTE = 'companies.rooms.messages.write';

    /**
     * Nejdelší text, horní mez API (rozhodnutí manažera k PR #463).
     * TODO(#243): kolik znaků unese SMS, určí modul kanálu SMS podle operátora.
     */
    public const int MAX_TEXT = 10000;

    /**
     * Je požadavek „Píšu sám“? Text se nemění ani o znak, takže nesmí projít ořezem mezer
     * (`TrimStrings`). Ten běží před směrováním, proto se routa pozná podle jména a shody
     * s požadavkem, ne podle opsané cesty.
     */
    public static function verbatim(Request $request): bool
    {
        return app(Router::class)->getRoutes()->getByName(self::ROUTE)?->matches($request) ?? false;
    }

    /**
     * Text zprávy zákazníka z formuláře mimo aplikaci (výloha, portál): neprázdný, nejvýš {@see self::MAX_TEXT}
     * znaků, bez znaku NUL a v platném UTF-8. Neplatné UTF-8 by spadlo až v databázi (500, #920).
     *
     * @phpstan-assert-if-true string $text
     */
    public static function isMessage(mixed $text): bool
    {
        return is_string($text)
            && ! str_contains($text, "\0")
            && mb_check_encoding($text, 'UTF-8')
            && Validator::make(['text' => $text], ['text' => ['required', 'max:'.self::MAX_TEXT]])->passes();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:'.self::MAX_TEXT],
            'channel' => ['sometimes', 'nullable', 'string', 'max:32'],
            'morning' => ['sometimes', 'boolean'],
        ];
    }

    /** Text přesně tak, jak přišel. */
    public function text(): string
    {
        return $this->string('text')->value();
    }

    /** Kanál, který řemeslník vybral; `null` = kanál, kterým zákazník psal naposledy. */
    public function channel(): ?string
    {
        return $this->filled('channel') ? $this->string('channel')->value() : null;
    }

    /** Řemeslník zvolil „Ráno v …“ místo „Poslat“ (#465); bez volby `false`. */
    public function morning(): bool
    {
        return $this->boolean('morning');
    }
}
