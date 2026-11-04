<?php

namespace App\Http\Responses;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Rejection;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\TrackHttpRequest;
use Illuminate\Foundation\Configuration\Exceptions;

/**
 * Klíč požadavku (`Idempotency-Key`, {@see RequireIdempotencyKey}) už patří jinému příkazu:
 * telefon poslal stejný klíč s jiným obsahem nebo na jiný endpoint. U požadavku za middlewarem
 * `idempotent` je to odmítnutí 422 s kódem `idempotency_key_reused`, které klient opraví novým
 * klíčem, ne chyba serveru 500 (#170). Jinde (routa bez `idempotent`, fronta, příkazy) klíč
 * odvodil server, takže kolize je chyba kódu: zůstává výjimkou, 500, a hlásí se.
 */
final class IdempotencyKeyReused
{
    public const string CODE = 'idempotency_key_reused';

    public const string MESSAGE = 'Aplikace poslala jiný požadavek se stejným klíčem. Zkus to znovu.';

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->map(IdempotencyKeyConflict::class, fn (IdempotencyKeyConflict $conflict) => app(TrackHttpRequest::class)->handling() && RequireIdempotencyKey::has(request())
            ? new Rejection(self::CODE, self::MESSAGE)
            : $conflict);
    }
}
