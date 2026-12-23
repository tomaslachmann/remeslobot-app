<?php

namespace App\Domain\Subscriptions\Arrears;

use App\Domain\Subscriptions\Subscription;
use App\Support\Time\LocalDate;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Lhůty nezaplaceného předplatného ve dnech firmy (#320): jediné místo, kde se počítají. Rozhodnutí
 * zakladatele 5. 11. 2026: „14 + 14 dní (Recommended)“, tedy splatnost 14 dní a úsporný režim 14 dní po
 * splatnosti, po upozornění.
 */
final readonly class Arrears
{
    private const int DUE_DAYS = 14;

    private const int GRACE_DAYS = 14;

    private function __construct(
        public CarbonImmutable $since,
        /** Poslední den, kdy je platba včas. */
        public LocalDate $dueOn,
        /** První den úsporného režimu, když platba do té doby nepřijde. */
        public LocalDate $restrictedFrom,
    ) {}

    /** Lhůty předplatného, nebo `null`, když žádná neprošlá platba nečeká na zaplacení. */
    public static function of(Subscription $subscription, Timezone $timezone): ?self
    {
        $since = $subscription->unpaid_since;
        if ($since === null) {
            return null;
        }
        $dueOn = $timezone->localDate($since)->plusDays(self::DUE_DAYS);

        return new self($since, $dueOn, $dueOn->plusDays(self::GRACE_DAYS));
    }

    public function overdue(LocalDate $today): bool
    {
        return $today->compare($this->dueOn) > 0;
    }

    public function restricted(LocalDate $today): bool
    {
        return $today->compare($this->restrictedFrom) >= 0;
    }

    /** Klíč jednoho nezaplacení: další neprošlá platba po zaplacení má jiný. */
    public function key(string $subscriptionId): string
    {
        return "{$subscriptionId}:{$this->since->toIso8601ZuluString('microsecond')}";
    }
}
