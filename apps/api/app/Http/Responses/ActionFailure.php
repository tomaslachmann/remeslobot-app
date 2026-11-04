<?php

namespace App\Http\Responses;

use App\Domain\Actions\AggregateVersion;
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
     * Text 409 zastaralé verze (kód `conflict`) z {@see self::from()} pro řemeslníka, tyká mu
     * (#355). Jiné 409 mají vlastní text: {@see SignInError} vrací 409 u identity či zařízení
     * jiného účtu (`identity_taken`, `identity_present`, `device_taken`) s textem odmítnutí
     * přihlášení. Obecné texty {@see GenericErrorMessages} (#365) se 409 netýkají: přepisují jen
     * 401, 404 a 500 vykreslené z výjimky, kdežto 409 je vždy odpověď vrácená kontrolerem.
     * Důvod konfliktu v záznamu příkazu je technický (který agregát a jaká verze,
     * {@see AggregateVersion}) a klientovi nejde nikdy, ani při opakování se stejným
     * idempotenčním klíčem.
     */
    public const string CONFLICT_MESSAGE = 'Údaje se mezitím změnily. Načti je znovu a zkus to ještě jednou.';

    /**
     * Neprovedený příkaz akce s očekávanou verzí: zastaralá verze je 409 s kódem `conflict`
     * a obecným textem, odmítnutí 422 s kódem akce (třeba `owner_required`). `$action` musí být
     * akce, z níž `$result` vzešel, ale použije se jen jako typ (nic se z ní nečte ani neověřuje):
     * 409 se do kontraktu endpointu dostane jen přes akci, která konflikt vrátit může.
     */
    public static function from(ExpectsVersion $action, Result $result): JsonResponse
    {
        return $result->outcome === Outcome::Conflict
            ? self::versionConflict()
            : response()->json(['code' => $result->rejectionCode($result->outcome->value), 'message' => (string) $result->reason], 422);
    }

    /**
     * Přehraný konflikt dřív, než lze znovu sestavit akci (např. bez dotazu do registru).
     * Typ `$type` hlídá PHPStan, za běhu se neověřuje (jako ostatní `class-string` v aplikaci).
     *
     * @param  class-string<ExpectsVersion>  $type
     */
    public static function replayed(string $type, Result $result): JsonResponse
    {
        if ($result->outcome !== Outcome::Conflict || ! $result->replayed) {
            throw new LogicException('Přehrát lze jen konflikt akce s očekávanou verzí.');
        }

        return self::versionConflict();
    }

    private static function versionConflict(): JsonResponse
    {
        return response()->json(['code' => Outcome::Conflict->value, 'message' => self::CONFLICT_MESSAGE], 409);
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
}
