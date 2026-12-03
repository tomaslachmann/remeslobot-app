<?php

namespace App\Http\Middleware\Webhooks;

use App\Domain\Sms\Vonage\VonageWebhookSignature;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Pustí webhook Vonage (`/webhooks/vonage/*`) dál jen s platným podpisem nad syrovým tělem
 * požadavku (#1033). Jinak 401 s obecným textem, dřív než kontroler cokoli přečte nebo zapíše.
 *
 * TODO(#241): implementovat `RejectingMiddleware`, ať kontrakt popíše 401 u tras webhooků.
 */
final readonly class VerifyVonageSignature
{
    public function __construct(private VonageWebhookSignature $signature) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->signature->valid($request->bearerToken(), $request->getContent())) {
            throw new HttpException(401);
        }

        /** @var Response */
        return $next($request);
    }
}
