<?php

namespace App\Http\Requests\Rooms;

use App\Domain\Rooms\Channels\Channels;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * „Píšu sám“ (#180): text, který řemeslník zákazníkovi napsal, beze změny, a kanál, který
 * vybral (bez něj výchozí).
 */
final class WriteRoomMessageRequest extends FormRequest
{
    /** Nejdelší text (moje volba, implementace #180). */
    public const int MAX_TEXT = 10000;

    /**
     * Je požadavek „Píšu sám“? Text se nemění ani o znak, takže nesmí projít ořezem mezer
     * (`TrimStrings`). Ten běží před směrováním, proto se požadavek pozná podle cesty, ne routy.
     */
    public static function verbatim(Request $request): bool
    {
        return $request->isMethod('POST') && $request->is('api/companies/*/rooms/*/messages');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:'.self::MAX_TEXT],
            'channel' => ['sometimes', 'nullable', 'string', Rule::in(app(Channels::class)->names())],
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
}
