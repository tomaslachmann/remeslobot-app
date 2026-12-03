<?php

namespace App\Http\Middleware\Webhooks;

use App\Domain\Sms\Vonage\VonageWebhookSignature;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí webhook Vonage (`/webhooks/vonage/*`) dál jen s platným podpisem nad syrovým tělem
 * požadavku (#1033). Jinak 401 s obecným textem, dřív než kontroler cokoli přečte nebo zapíše;
 * kontrakt ho u tras webhooků popíše stejně jako 401 za `user` ({@see RejectingMiddleware}).
 */
final readonly class VerifyVonageSignature implements RejectingMiddleware
{
    public function __construct(private VonageWebhookSignature $signature) {}

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->signature->valid($request->bearerToken(), $request->getContent())) {
            throw new AuthenticationException;
        }

        /** @var Response */
        return $next($request);
    }
}
