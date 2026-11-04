<?php

namespace App\Http\Middleware\Rejections;

use App\Http\OpenApi\MiddlewareResponses;
use Throwable;

/**
 * Middleware, které požadavek odmítne dřív, než dojde ke kontroleru (neplatný token, cizí firma).
 * Výjimky popíše kontrakt u každé routy za tímto middlewarem ({@see MiddlewareResponses}, #354).
 */
interface RejectingMiddleware
{
    /** @return list<class-string<Throwable>> výjimky, které middleware vyhodí místo puštění dál */
    public static function rejections(): array;
}
