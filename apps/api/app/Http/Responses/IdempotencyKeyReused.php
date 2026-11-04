<?php

namespace App\Http\Responses;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Rejection;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Middleware\TrackHttpRequest;
use Illuminate\Foundation\Configuration\Exceptions;

/**
 * Klíč požadavku (`Idempotency-Key`, {@see RequireIdempotencyKey}) už patří jinému příkazu:
 * telefon poslal stejný klíč s jiným obsahem nebo na jiný endpoint. Během HTTP požadavku je to
 * odmítnutí 422 s kódem `idempotency_key_reused`, které klient opraví novým klíčem, ne chyba
 * serveru 500 (#170). Ve frontě a v příkazech zůstává výjimkou: tam je to chyba kódu.
 */
final class IdempotencyKeyReused
{
    public const string CODE = 'idempotency_key_reused';

    public const string MESSAGE = 'Aplikace poslala jiný požadavek se stejným klíčem. Zkus to znovu.';

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->map(IdempotencyKeyConflict::class, fn (IdempotencyKeyConflict $conflict) => app(TrackHttpRequest::class)->handling()
            ? new Rejection(self::CODE, self::MESSAGE)
            : $conflict);
    }
}
