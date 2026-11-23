<?php

namespace App\Http\Responses;

use App\Domain\Files\FileRejected;
use App\Http\OpenApi\Rejections\PostTooLargeResponse;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Exceptions\PostTooLargeException;

/**
 * Požadavek větší než `post_max_size` (Dockerfile, #504) odmítne framework dřív, než dojde ke kontroleru.
 * Klient dostane 413 s tvarem odmítnutí a kódem `file_too_large`, stejným jako u souboru nad limitem
 * obsahu, a český text místo anglického z frameworku. Kontrakt popisuje {@see PostTooLargeResponse}.
 */
final class PostTooLarge
{
    public const int STATUS = 413;

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(function (PostTooLargeException $error) {
            $rejection = FileRejected::tooLarge();

            return response()->json(['code' => $rejection->reasonCode, 'message' => $rejection->getMessage()], self::STATUS);
        });
    }
}
