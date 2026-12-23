<?php

namespace App\Http\Controllers\Webhooks;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Subscriptions\Actions\RecordFailedPayment;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Arrears\ArrearsNotices;
use App\Domain\Subscriptions\Arrears\UnpaidSubscriptionsCommand;
use App\Domain\Subscriptions\Gateways\FailedPayment;
use App\Domain\Subscriptions\Gateways\PaymentGateways;
use App\Domain\Subscriptions\Gateways\PeriodPayment;
use App\Domain\Subscriptions\Subscription;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use UnexpectedValueException;

final readonly class SubscriptionPaymentController
{
    public function __construct(private PaymentGateways $gateways, private Actions $actions, private ArrearsNotices $notices) {}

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
            $failure = $payment === null ? $provider->failedPayment($request->getContent()) : null;
        } catch (UnexpectedValueException $e) {
            Log::critical('Platbu předplatného z webhooku nejde přečíst; nic se nezměnilo.', ['gateway' => $provider->name(), 'reason' => $e->getMessage()]);

            return response()->noContent();
        }
        if ($payment !== null) {
            $this->paid($provider->name(), $payment);
        } elseif ($failure !== null) {
            $this->failed($provider->name(), $failure);
        } else {
            Log::info('Webhook plateb není platba období; nic se nezměnilo.', ['gateway' => $provider->name()]);
        }

        return response()->noContent();
    }

    private function paid(string $gateway, PeriodPayment $payment): void
    {
        $key = "subscription_payment:{$gateway}:{$payment->paymentId}";
        $result = $this->record(
            $payment->companyId, $payment->subscriptionId, $key,
            new RecordPeriodPayment($payment->subscriptionId, $gateway, $payment->billingPeriod, $payment->amount, $payment->currency, $payment->paidAt->toIso8601String()),
            ['gateway' => $gateway, 'payment_id' => $payment->paymentId, 'company_id' => $payment->companyId, 'subscription_id' => $payment->subscriptionId, 'amount' => $payment->amount],
        );
        // Z uloženého výsledku: opakované doručení po pádu větu doplní, podruhé ji nenapíše.
        if ($result !== null && ($result->data['arrears_ended'] ?? null) === true) {
            $this->notices->paid($payment->companyId, $key, ($result->data['restored'] ?? null) === true);
        }
    }

    /** Lhůty zapíše akce, větu řemeslníkovi do hodiny {@see UnpaidSubscriptionsCommand}. Klíč má i okamžik: další pokus o tutéž platbu není konflikt. */
    private function failed(string $gateway, FailedPayment $failure): void
    {
        $failedAt = $failure->failedAt->toIso8601ZuluString();
        $this->record(
            $failure->companyId, $failure->subscriptionId, "subscription_payment_failed:{$gateway}:{$failure->paymentId}:{$failedAt}",
            new RecordFailedPayment($failure->subscriptionId, $gateway, $failedAt),
            ['gateway' => $gateway, 'payment_id' => $failure->paymentId, 'company_id' => $failure->companyId, 'subscription_id' => $failure->subscriptionId],
        );
    }

    /**
     * Zapíše platbu za firmu z platby; co zapsat nejde, je `critical` se `$trace`.
     *
     * @param  array<string, string|int>  $trace
     */
    private function record(string $companyId, string $subscriptionId, string $key, Action $action, array $trace): ?Result
    {
        // Neznámá firma i předplatné jiné firmy skončí stejně: v kontextu firmy z platby předplatné není.
        if (! CompanyContext::run($companyId, fn () => Subscription::query()->whereKey($subscriptionId)->exists())) {
            Log::critical('Platba k předplatnému, které firma nemá; nic se nezměnilo.', $trace);

            return null;
        }
        try {
            $result = $this->actions->run(Actor::system($companyId), $action, $key);
        } catch (IdempotencyKeyConflict) {
            Log::critical('Táž platba předplatného přišla znovu s jiným obsahem; platí první.', $trace);

            return null;
        }
        if (! $result->ok()) {
            Log::critical('Platba předplatného se nezapsala.', [...$trace, 'reason' => $result->reason]);

            return null;
        }

        return $result;
    }
}
