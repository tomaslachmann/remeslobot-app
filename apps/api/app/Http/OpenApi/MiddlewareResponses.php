<?php

namespace App\Http\OpenApi;

use App\Domain\Actions\Rejection;
use App\Http\Middleware\Rejections\MiddlewareRejections;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use App\Http\OpenApi\Rejections\RejectionSchemas;
use App\Http\OpenApi\Rejections\StatusResponses;
use Dedoc\Scramble\Extensions\OperationExtension;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\Reference;
use Dedoc\Scramble\Support\Generator\Response;
use Dedoc\Scramble\Support\RouteInfo;
use Dedoc\Scramble\Support\Type\ObjectType;
use LogicException;

/**
 * Popíše odpovědi, kterými požadavek odmítne middleware routy dřív, než dojde ke kontroleru
 * (#354): za `user` neplatný token (401), za `company` cizí firma (404). Které výjimky to jsou,
 * říká middleware samo ({@see RejectingMiddleware}); odpověď s tělem z nich udělá Scramble stejně
 * jako z výjimek kontroleru, sdílenou v `components/responses`. Nová routa za middlewarem
 * popis dostane sama.
 */
final class MiddlewareResponses extends OperationExtension
{
    public function handle(Operation $operation, RouteInfo $routeInfo): void
    {
        $schemas = new RejectionSchemas($this->openApiTransformer->getComponents());
        foreach (MiddlewareRejections::ofRoute($routeInfo->route) as $exception) {
            // Odmítnutí s kódem (422) popíše RejectionResponses, Scramble z něj odpověď neudělá (#920).
            if (is_a($exception, Rejection::class, true)) {
                continue;
            }
            $response = $this->openApiTransformer->toResponse(new ObjectType($exception))
                ?? throw new LogicException("Scramble nezná odpověď na {$exception}.");
            self::add($operation, $routeInfo, $response, $schemas);
        }
    }

    /**
     * Stav, který operace už popisuje jen stejným tělem (třeba 404 nenalezeného modelu), zůstane.
     * Stejné tělo vedle jiných se stejným stavem zůstane jen u odmítnutí, která pak
     * {@see RejectionResponses} sloučí do jedné odpovědi (422 validace klíče vedle `invalid_ico`,
     * #414). Jinak by kontrakt jiné tělo tiše ztratil (serializace nechá jednu odpověď na stav),
     * proto export shodí.
     */
    private static function add(Operation $operation, RouteInfo $route, Response|Reference $response, RejectionSchemas $schemas): void
    {
        $resolved = $response instanceof Reference ? $response->resolve() : $response;
        if (! $resolved instanceof Response) {
            throw new LogicException('Odkaz na odpověď middleware nevede na odpověď.');
        }
        $code = (int) $resolved->code;
        $existing = StatusResponses::of($operation, $code);
        if ($existing === []) {
            $operation->addResponse($response);

            return;
        }
        $bodies = array_values(array_unique(array_map(self::body(...), $existing)));
        $described = $bodies === [self::body($resolved)]
            || (in_array(self::body($resolved), $bodies, true) && RejectionResponses::merges($operation, $route, $code, $schemas));
        if (! $described) {
            throw new LogicException("Operace {$operation->method} {$operation->path} už má jiné tělo odpovědi {$code}, než vrací middleware. Sjednoť tělo s tím, které vrací middleware, nebo popis rozšiř o obě varianty.");
        }
    }

    private static function body(Response $response): string
    {
        return json_encode($response->content, JSON_THROW_ON_ERROR);
    }
}
