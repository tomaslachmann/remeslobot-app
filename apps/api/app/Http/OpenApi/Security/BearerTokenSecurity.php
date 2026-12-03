<?php

namespace App\Http\OpenApi\Security;

use App\Http\Middleware\Rejections\MiddlewareRejections;
use App\Http\OpenApi\MiddlewareResponses;
use Dedoc\Scramble\Configuration\OperationTransformers;
use Dedoc\Scramble\Configuration\SecurityDocumentationContext;
use Dedoc\Scramble\Contracts\SecurityDocumentationStrategy;
use Dedoc\Scramble\GeneratorConfig;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\Operation;
use Dedoc\Scramble\Support\Generator\SecuritySchemes\HttpSecurityScheme;
use Dedoc\Scramble\Support\RouteInfo;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Routing\Route;

/**
 * Bearer token mobilu (#13) routa vyžaduje, právě když ji některé middleware odmítne neplatným
 * tokenem (`AuthenticationException`). Je to týž zdroj, ze kterého kontrakt píše 401
 * ({@see MiddlewareResponses}), takže operace s 401 nemůže tvrdit, že je veřejná. Ostatní routy
 * mají `security: []`. Webhook poskytovatele (Vonage, #241) má 401 z neplatného podpisu v téže
 * hlavičce, proto v kontraktu `security: []` taky nemá, i když token mobilu nechce. Scramble `MiddlewareAuthSecurityStrategy` porovnává jen zapsané názvy
 * middleware a třídu, skupinu ani `company.without_transaction` nepozná.
 */
final class BearerTokenSecurity implements SecurityDocumentationStrategy
{
    public function configure(SecurityDocumentationContext $context): GeneratorConfig
    {
        if (! $context->routes->contains(fn (Route $route) => self::requiresToken($route))) {
            return $context->config;
        }

        return $context->config
            ->withDocumentTransformers(function (OpenApi $openApi): void {
                $openApi->secure((new HttpSecurityScheme('bearer'))->as('http'));
            })
            ->withOperationTransformers(function (OperationTransformers $transformers): void {
                $transformers->prepend(function (Operation $operation, RouteInfo $routeInfo): void {
                    if (! self::requiresToken($routeInfo->route)) {
                        $operation->security = [];
                    }
                });
            });
    }

    private static function requiresToken(Route $route): bool
    {
        return in_array(AuthenticationException::class, MiddlewareRejections::ofRoute($route), true);
    }
}
