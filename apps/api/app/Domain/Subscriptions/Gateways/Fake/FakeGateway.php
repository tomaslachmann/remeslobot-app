<?php

namespace App\Domain\Subscriptions\Gateways\Fake;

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
        $event = json_decode($body, true);
        if (! is_array($event) || ($event['type'] ?? null) !== self::PAID) {
            return null;
        }
        $text = fn (string $key): ?string => is_string($event[$key] ?? null) && $event[$key] !== '' ? $event[$key] : null;
        [$id, $company, $subscription, $period, $currency] = array_map($text, ['payment_id', 'company_id', 'subscription_id', 'billing_period', 'currency']);
        $amount = $event['amount'] ?? null;
        $at = self::moment($text('paid_at') ?? '');
        if ($id === null || strlen($id) > self::MAX_PAYMENT_ID_LENGTH || $company === null || ! Str::isUuid($company) || $subscription === null
            || ! Str::isUuid($subscription) || $period === null || $currency === null || ! is_int($amount) || $at === null) {
            throw new UnexpectedValueException('Přijatá platba nemá všechny údaje v očekávaném tvaru.');
        }

        return new PeriodPayment($id, strtolower($company), strtolower($subscription), $period, $amount, $currency, $at);
    }

    /** Podpis těla pro `X-Fake-Signature`; `null` bez nastaveného tajemství. Podepisuje jím test a vývojář. */
    public static function signature(string $body): ?string
    {
        $secret = config(self::SECRET_CONFIG);

        return is_string($secret) && $secret !== '' ? hash_hmac('sha256', $body, $secret) : null;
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
