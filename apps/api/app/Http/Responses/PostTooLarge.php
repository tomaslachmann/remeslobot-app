<?php

namespace App\Http\Responses;

use App\Domain\Actions\Rejection;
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
        $exceptions->render(fn (PostTooLargeException $error) => response()->json(
            ['code' => FileRejected::TOO_LARGE, 'message' => self::rejection()->getMessage()],
            self::STATUS,
        ));
    }

    public static function rejection(): Rejection
    {
        return new Rejection(FileRejected::TOO_LARGE, 'Soubor překračuje povolenou velikost.');
    }
}
