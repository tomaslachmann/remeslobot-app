<?php

namespace App\Http\Responses;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use Illuminate\Http\JsonResponse;

/**
 * Neprovedený příkaz jako odpověď API ve tvaru odmítnutí (`code`, `message`): zastaralá verze
 * je 409 s kódem `conflict`, odmítnutí akce 422 s jejím kódem (třeba `owner_required`).
 */
final class ActionFailure
{
    public static function from(Result $result): JsonResponse
    {
        $body = ['code' => self::code($result), 'message' => (string) $result->reason];

        return $result->outcome === Outcome::Conflict
            ? response()->json($body, 409)
            : response()->json($body, 422);
    }

    /**
     * Neprovedený příkaz akce, která verzi nehlídá (konflikt nevrací), jako odmítnutí: HTTP
     * handler z něj udělá 422 a kontrakt endpointu 409 neslibuje.
     */
    public static function rejection(Result $result): Rejection
    {
        return new Rejection(self::code($result), (string) $result->reason);
    }

    /** Kód odmítnutí z dat výsledku, jinak výsledek příkazu (`conflict`). */
    private static function code(Result $result): string
    {
        $code = $result->data['code'] ?? null;

        return is_string($code) ? $code : $result->outcome->value;
    }
}
