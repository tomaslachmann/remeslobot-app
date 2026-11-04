<?php

namespace App\Http\OpenApi;

use App\Http\OpenApi\Rejections\BodyVariants;
use App\Http\OpenApi\Rejections\RejectionSchemas;
use App\Http\OpenApi\Rejections\RejectionStatus;
use App\Http\OpenApi\Rejections\Statuses\Conflict;
use App\Http\OpenApi\Rejections\Statuses\TooManyRequests;
use App\Http\OpenApi\Rejections\Statuses\UnprocessableContent;
use App\Http\OpenApi\Rejections\StatusResponses;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\RouteInfo;

/**
 * Popíše odmítnutí (409, 422, 429) jedním sdíleným schématem `Rejection` tam, kde vzniká:
 * z výjimky, kterou zpracuje HTTP handler, z odvozené odpovědi a z limiteru routy. Nový
 * endpoint tak popis dostane sám. Stavy jsou moduly za {@see RejectionStatus}.
 */
final class RejectionResponses extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $schemas = new RejectionSchemas($this->openApiTransformer->getComponents());
        foreach (self::statuses() as $status) {
            self::document($operation, $routeInfo, $status, $schemas);
        }
    }

    /** @return list<RejectionStatus> */
    private static function statuses(): array
    {
        return [new Conflict, new UnprocessableContent, new TooManyRequests];
    }

    /**
     * Sloučí tato extension odpovědi operace se stavem `$code` do jedné (tělo `anyOf` všech
     * variant)? Jen tehdy smí jiná extension nechat vedle sebe víc odpovědí s tímto stavem.
     */
    public static function merges(Operation $operation, RouteInfo $route, int $code, RejectionSchemas $schemas): bool
    {
        foreach (self::statuses() as $status) {
            if ($status->code() === $code) {
                return self::rejects($operation, $route, $status, $schemas);
            }
        }

        return false;
    }

    private static function rejects(Operation $operation, RouteInfo $route, RejectionStatus $status, RejectionSchemas $schemas): bool
    {
        return BodyVariants::of(StatusResponses::of($operation, $status->code()), $schemas)->rejects() || $status->rejects($route);
    }

    private static function document(Operation $operation, RouteInfo $route, RejectionStatus $status, RejectionSchemas $schemas): void
    {
        if (! self::rejects($operation, $route, $status, $schemas)) {
            return;
        }
        $responses = StatusResponses::of($operation, $status->code());
        $variants = BodyVariants::of($responses, $schemas);

        $merged = StatusResponses::merge($status->code(), $responses, $variants->withRejection(), $variants->description());
        StatusResponses::replace($operation, $status->code(), $status->respond($merged, $schemas));
    }
}
