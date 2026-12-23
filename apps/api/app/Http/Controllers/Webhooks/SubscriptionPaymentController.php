<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Gateways\PaymentGateways;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

final readonly class SubscriptionPaymentController
{
    public function __construct(private PaymentGateways $gateways, private Actions $actions) {}

    /**
     * Platba předplatného od poskytovatele plateb.
     *
     * Volá jen poskytovatel plateb s podepsaným webhookem, ne mobil. Přijatá platba otevře firmě předplacené
     * období. Zapsanou, opakovanou i ignorovanou událost potvrdí 204; na jinou odpověď poskytovatel posílá znovu.
     * S vypnutými platbami nebo pro neznámého poskytovatele adresa neexistuje (404).
     */
    // Podpis poskytovatele ověřil `VerifyPaymentSignature` (401 je neplatný podpis, ne token mobilu). Do logu jdou jen ID a částka.
    // Přijatá platba, která období neotevřela, je `critical`: peníze odešly a musí to vidět člověk. Opakování by nepomohlo, proto 204.
    public function __invoke(Request $request, string $gateway): Response
    {
        $provider = $this->gateways->find($gateway) ?? abort(404);
        try {
            $payment = $provider->periodPayment($request->getContent());
        } catch (UnexpectedValueException $e) {
            Log::critical('Přijatou platbu předplatného nejde přečíst; nic se nezměnilo.', ['gateway' => $provider->name(), 'reason' => $e->getMessage()]);

            return response()->noContent();
        }
        if ($payment === null) {
            Log::info('Webhook plateb není přijatá platba období; nic se nezměnilo.', ['gateway' => $provider->name()]);

            return response()->noContent();
        }

        $trace = ['gateway' => $provider->name(), 'payment_id' => $payment->paymentId, 'company_id' => $payment->companyId, 'subscription_id' => $payment->subscriptionId, 'amount' => $payment->amount];
        // Neznámá firma i předplatné jiné firmy skončí stejně: v kontextu firmy z platby předplatné není.
        if (! CompanyContext::run($payment->companyId, fn () => Subscription::query()->whereKey($payment->subscriptionId)->exists())) {
            Log::critical('Platba k předplatnému, které firma nemá; nic se nezměnilo.', $trace);

            return response()->noContent();
        }
        try {
            $result = $this->actions->run(
                Actor::system($payment->companyId),
                new RecordPeriodPayment($payment->subscriptionId, $provider->name(), $payment->billingPeriod, $payment->amount, $payment->currency, $payment->paidAt->toIso8601String()),
                "subscription_payment:{$provider->name()}:{$payment->paymentId}",
            );
        } catch (IdempotencyKeyConflict) {
            Log::critical('Táž platba předplatného přišla znovu s jiným obsahem; platí první.', $trace);

            return response()->noContent();
        }
        if (! $result->ok()) {
            Log::critical('Platba předplatného se nezapsala.', [...$trace, 'reason' => $result->reason]);
        }

        return response()->noContent();
    }
}
