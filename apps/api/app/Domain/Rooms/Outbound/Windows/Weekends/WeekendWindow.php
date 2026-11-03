<?php

namespace App\Domain\Rooms\Outbound\Windows\Weekends;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Support\Time\WorkingHours;

/**
 * Okno firmy i o víkendu v běžných denních hodinách (rozhodnutí zakladatele 3. 11. 2026
 * k review #186: „podle mě v normalnich hodinach o vikendu poslat pripominku je ok“). Platí pro
 * připomínku termínu, jejíž lhůta může padnout na sobotu firmy, která v sobotu pracuje.
 *
 * Moje rozhodnutí (implementace): sobota a neděle, které okno firmy nemá, dostanou výchozí
 * denní hodiny okna (8–18); den, který řemeslník v okně sám nastavil, platí, jak je. Svátky
 * okno dál vynechá a vypnuté zahajování zůstane vypnuté.
 */
final readonly class WeekendWindow implements MessageWindow
{
    public const string NAME = 'weekends';

    private const array WEEKEND = [6, 7];

    public function name(): string
    {
        return self::NAME;
    }

    public function of(Company $company): WorkingHours
    {
        $week = InitiationWindow::of($company)->toArray();

        if (array_merge(...array_values($week)) === []) {
            return WorkingHours::fromArray($company->timezone, $week);
        }

        return WorkingHours::fromArray($company->timezone, $week + array_fill_keys(self::WEEKEND, InitiationWindow::DAYTIME));
    }
}
