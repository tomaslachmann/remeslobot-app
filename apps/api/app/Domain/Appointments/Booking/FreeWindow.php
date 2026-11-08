<?php

namespace App\Domain\Appointments\Booking;

use App\Support\Time\SignedTimeRangeId;
use App\Support\Time\TimeRange;

/**
 * Volné okno, jak ho Bára dostala z kalendáře (#711): `id` nese v sobě čas okna a délku času, který
 * se do něj vybírá, a patří jedné firmě a jednomu členovi. Bez výsledku `free_slots` ho nikdo
 * nesloží a cizí firmě nesedí. Čas i délku podle něj jde kdykoli znovu ověřit v kalendáři.
 */
final readonly class FreeWindow
{
    private const string PREFIX = 'window';

    public string $id;

    /**
     * @param  TimeRange  $during  celé okno
     * @param  int|null  $minutes  délka času v okně; `null` = délku druh neurčuje (práce)
     */
    public function __construct(string $companyId, public string $workerUserId, public TimeRange $during, public ?int $minutes)
    {
        $this->id = SignedTimeRangeId::of(self::PREFIX, $companyId, $workerUserId, $during, $minutes ?? 0);
    }

    /** Okno z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše. */
    public static function fromId(string $id, string $companyId, string $workerUserId): ?self
    {
        $read = SignedTimeRangeId::read($id, self::PREFIX, $companyId, $workerUserId, withNumber: true);
        if ($read === null) {
            return null;
        }
        [$during, $minutes] = $read;

        return new self($companyId, $workerUserId, $during, $minutes > 0 ? $minutes : null);
    }
}
