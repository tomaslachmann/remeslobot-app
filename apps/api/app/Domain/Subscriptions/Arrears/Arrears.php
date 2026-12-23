<?php

namespace App\Domain\Subscriptions\Arrears;

use App\Domain\Subscriptions\Subscription;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Lhůty nezaplaceného předplatného ve dnech firmy (#320): jediné místo, kde se počítají. Rozhodnutí
 * zakladatele 23. 12. 2026: „Kratší: 7 + 7 dní“, tedy splatnost 7 dní a úsporný režim po dalších 7, po upozornění
 * (dřív „14 + 14 dní“ z 5. 11. 2026). Proto běží až od prvního upozornění, které řemeslník dostal
 * (`arrears_notified_at`): bez něj lhůty nejsou a úsporný režim nezačne.
 */
final readonly class Arrears
{
    private const int DUE_DAYS = 7;

    private const int GRACE_DAYS = 7;

    private function __construct(
        private string $subscriptionId,
        public CarbonImmutable $since,
        /** Poslední den, kdy je platba včas. */
        public LocalDate $dueOn,
        /** První den úsporného režimu, když platba do té doby nepřijde. */
        public LocalDate $restrictedFrom,
    ) {}

    /** Lhůty předplatného, nebo `null`, když žádná neprošlá platba nečeká na zaplacení nebo na ni nikdo neupozornil. */
    public static function of(Subscription $subscription, Timezone $timezone): ?self
    {
        $since = $subscription->arrears_notified_at;
        if ($since === null) {
            return null;
        }
        $dueOn = $timezone->localDate($since)->plusDays(self::DUE_DAYS);

        return new self($subscription->id, $since, $dueOn, $dueOn->plusDays(self::GRACE_DAYS));
    }

    /** Jestli nezaplacení už začalo a lhůty ještě čekají na první upozornění. */
    public static function awaitsNotice(Subscription $subscription, CarbonImmutable $now): bool
    {
        return $subscription->arrears_notified_at === null && $subscription->unpaid_since?->lessThanOrEqualTo($now) === true;
    }

    /**
     * Od kdy je předplatné nezaplacené, když platba neprošla `$failed`: nejdřív po konci toho, co má firma zaplacené
     * nebo zdarma. Jediná definice pro neprošlou i přijatou platbu, výsledek proto nezávisí na pořadí webhooků.
     */
    public static function unpaidSince(Subscription $subscription, CarbonImmutable $failed): CarbonImmutable
    {
        return $failed->max($subscription->paid_period_end ?? $failed)->max($subscription->trial_ends_at ?? $failed);
    }

    public function overdue(LocalDate $today): bool
    {
        return $today->compare($this->dueOn) > 0;
    }

    public function restricted(LocalDate $today): bool
    {
        return $today->compare($this->restrictedFrom) >= 0;
    }

    /** Klíč jedněch lhůt předplatného: další neprošlá platba po zaplacení má jiný. */
    public function key(): string
    {
        return "{$this->subscriptionId}:{$this->since->toIso8601ZuluString('microsecond')}";
    }
}
