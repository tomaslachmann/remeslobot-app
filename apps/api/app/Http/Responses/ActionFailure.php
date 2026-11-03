<?php

namespace App\Http\Responses;

use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use Illuminate\Http\JsonResponse;
use LogicException;

/**
 * Neprovedený příkaz jako odpověď API ve tvaru odmítnutí (`code`, `message`). Zda endpoint může
 * vrátit 409, určuje akce: konflikt verze vrací jen akce s očekávanou verzí ({@see ExpectsVersion}).
 */
final class ActionFailure
{
    /**
     * Neprovedený příkaz akce s očekávanou verzí: zastaralá verze je 409 s kódem `conflict`,
     * odmítnutí 422 s kódem akce (třeba `owner_required`). Akce je tu kvůli typu: 409 se do
     * kontraktu endpointu dostane jen přes akci, která konflikt vrátit může.
     */
    public static function from(ExpectsVersion $action, Result $result): JsonResponse
    {
        $body = ['code' => self::code($result), 'message' => (string) $result->reason];

        return $result->outcome === Outcome::Conflict
            ? response()->json($body, 409)
            : response()->json($body, 422);
    }

    /**
     * Neprovedený příkaz akce, která verzi nenese (konflikt nevrací), jako odmítnutí: HTTP
     * handler z něj udělá 422 a kontrakt endpointu 409 neslibuje. Konflikt by tu byl chybou
     * volajícího (akce s očekávanou verzí patří do {@see self::from()}), ne odmítnutím.
     */
    public static function rejection(Result $result): Rejection
    {
        if ($result->outcome === Outcome::Conflict) {
            throw new LogicException('Konflikt verze vrací API jen přes ActionFailure::from (akce s očekávanou verzí).');
        }

        return new Rejection(self::code($result), (string) $result->reason);
    }

    /** Kód odmítnutí z dat výsledku, jinak výsledek příkazu (`conflict`). */
    private static function code(Result $result): string
    {
        $code = $result->data['code'] ?? null;

        return is_string($code) ? $code : $result->outcome->value;
    }
}
