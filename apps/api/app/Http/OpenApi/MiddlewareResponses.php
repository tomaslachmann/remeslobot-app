<?php

namespace App\Http\OpenApi;

use App\Http\Middleware\Rejections\MiddlewareRejections;
use App\Http\Middleware\Rejections\RejectingMiddleware;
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
        foreach (MiddlewareRejections::ofRoute($routeInfo->route) as $exception) {
            $response = $this->openApiTransformer->toResponse(new ObjectType($exception))
                ?? throw new LogicException("Scramble nezná odpověď na {$exception}.");
            self::add($operation, $response);
        }
    }

    /**
     * Stav, který operace už popisuje se stejným tělem (třeba 404 nenalezeného modelu nebo 422
     * validace vedle odmítnutí kontroleru), zůstane; ostatní odpovědi se stejným stavem sloučí
     * popis odmítnutí. Stav popsaný jen jiným tělem by kontrakt tiše ztratil, proto export shodí.
     */
    private static function add(Operation $operation, Response|Reference $response): void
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
        if (! in_array(self::body($resolved), array_map(self::body(...), $existing), true)) {
            throw new LogicException("Operace {$operation->method} {$operation->path} už má jiné tělo odpovědi {$code}, než vrací middleware. Sjednoť tělo s tím, které vrací middleware, nebo popis rozšiř o obě varianty.");
        }
    }

    private static function body(Response $response): string
    {
        return json_encode($response->content, JSON_THROW_ON_ERROR);
    }
}
