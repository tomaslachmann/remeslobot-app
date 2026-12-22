<?php

namespace App\Http\Middleware\Webhooks;

use App\Domain\Email\Inbound\Providers\InboundEmailProvider;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí webhook příchozího e-mailu (`/webhooks/email/inbound`, #242) dál jen tehdy, když ho nad syrovým tělem ověří
 * nastavený poskytovatel ({@see InboundEmailProvider::verified()}). Jinak 401 s obecným textem, dřív než kontroler cokoli
 * přečte nebo zapíše ({@see RejectingMiddleware}).
 */
final readonly class VerifyInboundEmail implements RejectingMiddleware
{
    public function __construct(private InboundEmailProvider $provider) {}

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->provider->verified($request->getContent(), $request->headers)) {
            Log::warning('Webhook příchozího e-mailu odmítnut.', ['provider' => $this->provider->name(), 'reason' => 'unverified']);

            throw new AuthenticationException;
        }

        /** @var Response */
        return $next($request);
    }
}
