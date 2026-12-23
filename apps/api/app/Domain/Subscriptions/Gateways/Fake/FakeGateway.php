<?php

namespace App\Domain\Subscriptions\Gateways\Fake;

use App\Domain\Subscriptions\Gateways\FailedPayment;
use App\Domain\Subscriptions\Gateways\PaymentGateway;
use App\Domain\Subscriptions\Gateways\PeriodPayment;
use App\Domain\Subscriptions\SubscriptionsServiceProvider;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * Fake poskytovatel plateb pro testy a vývoj (#319): nic nestrhává a nikam nevolá. Webhook je JSON
 *
 *     {"id": "evt_1", "type": "payment.succeeded", "payment_id": "pay_1", "company_id": "<uuid>", "subscription_id": "<uuid>",
 *      "billing_period": "month", "amount": 60379, "currency": "CZK", "paid_at": "2027-03-01T09:00:00+01:00"}
 *
 * neprošlá platba má `"type": "payment.failed"` a z údajů jen `payment_id`, `company_id`, `subscription_id` a `failed_at` (#320)
 * a hlavička `X-Fake-Signature` nese HMAC-SHA256 syrového těla tajemstvím
 * `SUBSCRIPTION_FAKE_GATEWAY_SECRET` ({@see signature()}). Bez tajemství (výchozí stav)
 * neprojde žádný webhook; v produkci se fake vůbec neregistruje ({@see SubscriptionsServiceProvider}).
 */
final class FakeGateway implements PaymentGateway
{
    public const string NAME = 'fake';

    public const string SIGNATURE_HEADER = 'x-fake-signature';

    public const string SECRET_CONFIG = 'subscriptions.fake_gateway_secret';

    /** Jediná událost, která je přijatou platbou období. */
    public const string PAID = 'payment.succeeded';

    /** Jediná událost, která je neprošlou platbou období. */
    public const string FAILED = 'payment.failed';

    private const int MAX_PAYMENT_ID_LENGTH = 100;

    public function name(): string
    {
        return self::NAME;
    }

    public function signed(string $body, array $headers): bool
    {
        $expected = self::signature($body);
        $given = $headers[self::SIGNATURE_HEADER] ?? null;

        return $expected !== null && is_string($given) && hash_equals($expected, $given);
    }

    public function periodPayment(string $body): ?PeriodPayment
    {
        $event = self::event($body, self::PAID);
        if ($event === null) {
            return null;
        }
        [$id, $company, $subscription, $at] = self::payment($event, 'paid_at');
        [$period, $currency, $amount] = [self::text($event, 'billing_period'), self::text($event, 'currency'), $event['amount'] ?? null];
        if ($period === null || $currency === null || ! is_int($amount)) {
            throw new UnexpectedValueException('Přijatá platba nemá všechny údaje v očekávaném tvaru.');
        }

        return new PeriodPayment($id, $company, $subscription, $period, $amount, $currency, $at);
    }

    public function failedPayment(string $body): ?FailedPayment
    {
        $event = self::event($body, self::FAILED);

        return $event === null ? null : new FailedPayment(...self::payment($event, 'failed_at'));
    }

    /** Podpis těla pro `X-Fake-Signature`; `null` bez nastaveného tajemství. Podepisuje jím test a vývojář. */
    public static function signature(string $body): ?string
    {
        $secret = config(self::SECRET_CONFIG);

        return is_string($secret) && $secret !== '' ? hash_hmac('sha256', $body, $secret) : null;
    }

    /** @return array<mixed>|null tělo webhooku, když je to událost `$type` */
    private static function event(string $body, string $type): ?array
    {
        $event = json_decode($body, true);

        return is_array($event) && ($event['type'] ?? null) === $type ? $event : null;
    }

    /** @param  array<mixed>  $event */
    private static function text(array $event, string $key): ?string
    {
        return is_string($event[$key] ?? null) && $event[$key] !== '' ? $event[$key] : null;
    }

    /**
     * Čí platba to je a kdy: společné pro přijatou i neprošlou.
     *
     * @param  array<mixed>  $event
     * @return array{string, string, string, CarbonImmutable} ID platby, firma, předplatné, okamžik
     */
    private static function payment(array $event, string $momentKey): array
    {
        [$id, $company, $subscription] = [self::text($event, 'payment_id'), self::text($event, 'company_id'), self::text($event, 'subscription_id')];
        $at = self::moment(self::text($event, $momentKey) ?? '');
        if ($id === null || strlen($id) > self::MAX_PAYMENT_ID_LENGTH || $company === null || ! Str::isUuid($company)
            || $subscription === null || ! Str::isUuid($subscription) || $at === null) {
            throw new UnexpectedValueException('Platba nemá ID, firmu, předplatné nebo okamžik v očekávaném tvaru.');
        }

        return [$id, strtolower($company), strtolower($subscription), $at];
    }

    /** Okamžik ve formátu ISO 8601 s posunem; cokoli jiného není okamžik platby. */
    private static function moment(string $value): ?CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat(DATE_ATOM, $value) ?: null;
        } catch (InvalidFormatException) {
            return null;
        }
    }
}
