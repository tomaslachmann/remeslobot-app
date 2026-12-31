<?php

namespace App\Domain\Rooms\Outbound\Morning;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\SendTime;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Volba „Ráno v …“ u „Píšu sám“ (#465, rozhodnutí zakladatele 16. 11. 2026, varianta B): v noci řemeslník místo „Poslat“
 * zvolí, že zpráva počká na začátek doby zpráv. Volbu času u karet řeší souhlas sám (#2550).
 */
final readonly class MorningSend
{
    public function __construct(private SendTime $sendTime, private RoomTimeline $timeline) {}

    /**
     * Kdy by teď zpráva s oknem `$window` ({@see MessageWindow}) a volbou „Ráno v …“ odešla. Volba je jen v noci
     * ({@see QuietHours::wall()}); přes den `null`, stejně jako když firma dobu zpráv vypnula. Firma je z aktivního kontextu.
     */
    public function at(Company $company, string $window): ?CarbonImmutable
    {
        // Jedno čtení hodin (#756 A5): noc i ráno ze stejného okamžiku.
        $now = $this->timeline->clock();

        return $this->sendTime->night($company, $now) ? $this->sendTime->windowOpensAt($company, $window, $now) : null;
    }
}
