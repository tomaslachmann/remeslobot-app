<?php

namespace App\Domain\Appointments\Booking;

use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;

/**
 * Volné okno, jak ho Bára dostala z kalendáře (#711): `id` nese v sobě čas okna a délku času, který
 * se do něj vybírá, a patří jedné firmě a jednomu členovi. Bez výsledku `free_slots` ho nikdo
 * nesloží a cizí firmě nesedí. Čas i délku podle něj jde kdykoli znovu ověřit v kalendáři.
 */
final readonly class FreeWindow
{
    public string $id;

    /**
     * @param  TimeRange  $during  celé okno
     * @param  int|null  $minutes  délka času v okně; `null` = délku druh neurčuje (práce)
     */
    public function __construct(string $companyId, string $workerUserId, public TimeRange $during, public ?int $minutes)
    {
        $times = $during->start->getTimestamp().':'.$during->end->getTimestamp().':'.($minutes ?? 0);
        $this->id = 'window:'.$times.':'.hash('sha256', $companyId.'|'.$workerUserId.'|'.$times);
    }

    /** Okno z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše. */
    public static function fromId(string $id, string $companyId, string $workerUserId): ?self
    {
        if (preg_match('/\Awindow:(\d{1,12}):(\d{1,12}):(\d{1,5}):[0-9a-f]{64}\z/', $id, $parts) !== 1 || (int) $parts[1] >= (int) $parts[2]) {
            return null;
        }
        $during = new TimeRange(CarbonImmutable::createFromTimestampUTC((int) $parts[1]), CarbonImmutable::createFromTimestampUTC((int) $parts[2]));
        $window = new self($companyId, $workerUserId, $during, (int) $parts[3] > 0 ? (int) $parts[3] : null);

        return hash_equals($window->id, $id) ? $window : null;
    }
}
