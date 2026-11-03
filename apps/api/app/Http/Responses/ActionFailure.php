<?php

namespace App\Http\Responses;

use App\Domain\Actions\Outcome;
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

    /** Kód odmítnutí z dat výsledku, jinak výsledek příkazu (`conflict`). */
    private static function code(Result $result): string
    {
        $code = $result->data['code'] ?? null;

        return is_string($code) ? $code : $result->outcome->value;
    }
}
