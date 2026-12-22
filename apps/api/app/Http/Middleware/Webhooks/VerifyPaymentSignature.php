<?php

namespace App\Http\Middleware\Webhooks;

use App\Domain\Subscriptions\Gateways\PaymentGateway;
use App\Domain\Subscriptions\Gateways\PaymentGateways;
use App\Domain\Subscriptions\Payments\PaymentSettings;
use App\Http\Middleware\Rejections\RejectingMiddleware;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pustí webhook plateb předplatného (`/webhooks/subscription-payments/{gateway}`, #319) dál jen s platným
 * podpisem poskytovatele z adresy nad syrovým tělem; podpis ověřuje jeho adaptér ({@see PaymentGateway}).
 * Jinak 401 s obecným textem, dřív než kontroler cokoli přečte nebo zapíše. S vypnutými platbami a pro
 * neznámého poskytovatele adresa neexistuje (404). Do logu jde jen jméno poskytovatele.
 */
final readonly class VerifyPaymentSignature implements RejectingMiddleware
{
    public function __construct(private PaymentGateways $gateways) {}

    public static function rejections(): array
    {
        return [AuthenticationException::class];
    }

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route('gateway');
        $gateway = PaymentSettings::enabled() && is_string($name) ? $this->gateways->find($name) : null;
        if ($gateway === null) {
            abort(404);
        }
        $headers = array_map(fn (array $values) => (string) ($values[0] ?? ''), $request->headers->all());
        if (! $gateway->signed($request->getContent(), $headers)) {
            Log::warning('Webhook plateb předplatného odmítnut.', ['gateway' => $gateway->name(), 'reason' => 'bad_signature']);

            throw new AuthenticationException;
        }

        /** @var Response */
        return $next($request);
    }
}
