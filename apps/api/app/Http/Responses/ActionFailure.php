<?php

namespace App\Http\Responses;

use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use Illuminate\Http\JsonResponse;

/**
 * Neprovedený příkaz jako odpověď API ve tvaru odmítnutí (`code`, `message`). Zda endpoint může
 * vrátit 409, určuje akce: konflikt verze vrací jen akce s očekávanou verzí ({@see ExpectsVersion}).
 */
final class ActionFailure
{
    /**
     * Neprovedený příkaz akce s očekávanou verzí: zastaralá verze je 409 s kódem `conflict`,
     * odmítnutí 422 s kódem akce (třeba `owner_required`). `$action` musí být akce, z níž `$result`
     * vzešel, ale použije se jen jako typ (nic se z ní nečte ani neověřuje): 409 se do kontraktu
     * endpointu dostane jen přes akci, která konflikt vrátit může.
     */
    public static function from(ExpectsVersion $action, Result $result): JsonResponse
    {
        $body = ['code' => self::code($result), 'message' => (string) $result->reason];

        return $result->outcome === Outcome::Conflict
            ? response()->json($body, 409)
            : response()->json($body, 422);
    }

    /**
     * Neprovedený příkaz akce, která verzi nenese, jako odmítnutí: HTTP handler z něj udělá 422
     * a kontrakt endpointu 409 neslibuje. Invariant: akce bez verze načítá agregát pod zámkem
     * řádku (`LockedAggregate::find`), takže konflikt vrátit nemůže. Konflikt tu proto není
     * odmítnutí, které klient opraví, ale chyba v kódu: akce s očekávanou verzí patří do
     * {@see self::from()}, nebo akce bez verze agregát pod zámkem nenačetla. Skončí 500 s logem.
     */
    public static function rejection(Result $result): Rejection
    {
        return new Rejection($result->rejectionCode($result->outcome->value), (string) $result->reason);
    }

    /** Kód odmítnutí z dat výsledku, jinak výsledek příkazu; konflikt má kód `conflict`. */
    private static function code(Result $result): string
    {
        return $result->outcome === Outcome::Conflict ? $result->outcome->value : $result->rejectionCode($result->outcome->value);
    }
}
