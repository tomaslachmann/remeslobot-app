<?php

namespace App\Domain\Subscriptions\Trial;

use App\Domain\Company\ReducedMode\Reasons\TrialEnd\EndTrial;
use App\Domain\Subscriptions\CalendarMonth;
use App\Domain\Subscriptions\Subscription;
use Carbon\CarbonImmutable;

/**
 * Zkušební období (CONTEXT: Zkušební období): měsíc zdarma s limitem 30 minut hovorů, které
 * parťák vyřídí (vize §9 pro veřejný launch, spec #1). Jeho konec převádí firmu do úsporného
 * režimu ({@see EndTrial}, #316).
 */
final class Trial
{
    public const int MINUTES = 30;

    /** Konec zkušebního období, které začíná v `$start`: jeden kalendářní měsíc. */
    public static function endsAt(CarbonImmutable $start): CarbonImmutable
    {
        return CalendarMonth::after($start);
    }

    /**
     * Skončilo do `$now` zkušební období firmě, která předplatné nemá? Kdo aspoň jednou zaplatil, předplatné má. Komu
     * platba neprošla, tomu běží lhůty nezaplaceného předplatného a úsporný režim začne až po nich (#320).
     */
    public static function endedWithoutSubscription(Subscription $subscription, CarbonImmutable $now): bool
    {
        return self::ended($subscription, $now)
            && $subscription->last_paid_at === null
            && $subscription->payment_failed_at === null;
    }

    /** Skončilo do `$now` zkušební období firmě, která aspoň jednou zaplatila (#2496)? Na konci zaplaceného období ani na pozdější neprošlé platbě nezáleží. */
    public static function endedPaid(Subscription $subscription, CarbonImmutable $now): bool
    {
        return self::ended($subscription, $now) && $subscription->last_paid_at !== null;
    }

    private static function ended(Subscription $subscription, CarbonImmutable $now): bool
    {
        return $subscription->trial_ends_at?->lessThanOrEqualTo($now) === true;
    }
}
