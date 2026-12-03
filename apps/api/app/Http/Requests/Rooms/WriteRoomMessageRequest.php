<?php

namespace App\Http\Requests\Rooms;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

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
     * Strop délky podle SMS se v kódu nedělá (rozhodnutí zakladatele 12. 11. 2026 v #243: „Pokyn v promptu a
     * měřit“); délku a cenu SMS měří #1035.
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
