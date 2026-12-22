<?php

namespace App\Domain\Subscriptions\Payments;

use LogicException;

final class PaymentSettings
{
    public static function enabled(): bool
    {
        $enabled = config(SubscriptionPayments::CONFIG);
        if (! is_bool($enabled)) {
            throw new LogicException('SUBSCRIPTION_PAYMENTS_ENABLED musí být true, false nebo prázdné.');
        }

        return $enabled;
    }

    /** Měsíční cena v haléřích bez DPH. Neplatný vstup nesmí zmizet přetypováním. */
    public static function monthlyPrice(): int
    {
        $raw = config('subscriptions.monthly_price');
        $price = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ((! is_int($raw) && ! is_string($raw)) || ! is_int($price)) {
            throw new LogicException('SUBSCRIPTION_MONTHLY_PRICE musí být kladná celá částka v haléřích bez DPH.');
        }

        return $price;
    }

    public static function freeIdentity(): ?string
    {
        $digest = config('subscriptions.free_pilot_identity');
        if ($digest === null || $digest === '') {
            return null;
        }
        if (! is_string($digest) || ! preg_match('/\A[0-9a-fA-F]{64}\z/', $digest)) {
            throw new LogicException('SUBSCRIPTION_FREE_PILOT_IDENTITY musí být 64 hexadecimálních znaků.');
        }

        return strtolower($digest);
    }
}
