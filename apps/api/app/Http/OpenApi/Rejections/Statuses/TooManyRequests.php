<?php

namespace App\Http\OpenApi\Rejections\Statuses;

use App\Http\OpenApi\Rejections\RejectionSchemas;
use App\Http\OpenApi\Rejections\RejectionStatus;
use App\Http\RateLimits;
use Dedoc\Scramble\Support\Generator\Header;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\Generator\Schema;
use Dedoc\Scramble\Support\Generator\Types\IntegerType;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Support\Str;

/**
 * 429: limit požadavků (`rate_limited`) nebo čekání u přihlášení (`locked`, `too_soon`,
 * `daily_limit`). Za běhu ji vždy skládá `SignInError`, proto je v kontraktu jednou, jako
 * sdílená odpověď s hlavičkou `Retry-After`, a endpointy na ni odkazují.
 */
final class TooManyRequests implements RejectionStatus
{
    private const string NAME = 'TooManyRequests';

    public function code(): int
    {
        return 429;
    }

    /** Routa za limiterem z {@see RateLimits} (middleware `throttle:{jméno}`). */
    public function rejects(RouteInfo $route): bool
    {
        return collect($route->route->gatherMiddleware())->contains(
            fn (mixed $middleware) => is_string($middleware)
                && Str::startsWith($middleware, 'throttle:')
                && RateLimits::defines(Str::after($middleware, 'throttle:')),
        );
    }

    /** Jiné tělo 429 než odmítnutí API nevrací, proto odkaz nahradí všechny odvozené varianty. */
    public function respond(Response $merged, RejectionSchemas $schemas): Reference
    {
        $components = $schemas->components;
        $reference = new Reference('responses', self::NAME, $components);
        if (array_key_exists(self::NAME, $components->responses)) {
            return $reference;
        }

        /** @var Schema $seconds */
        $seconds = Schema::fromType(new IntegerType);
        /** @var Schema $body */
        $body = Schema::fromType($schemas->rejection());
        $response = Response::make($this->code())
            ->setDescription('Příliš mnoho požadavků nebo pokusů; znovu až za `Retry-After` sekund (v těle `retry_after`).')
            ->setContent('application/json', $body)
            ->addHeader('Retry-After', new Header(description: 'Za kolik sekund to zkusit znovu.', required: true, schema: $seconds));

        return $components->add($reference, $response);
    }
}
