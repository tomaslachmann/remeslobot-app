<?php

namespace App\Domain\Rooms\Outbound\Windows\Weekends;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Questions\Weekend\WeekendQuestion;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Settings\OutboundSettings;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\Widening;
use App\Support\Time\WorkingHours;

/**
 * Okno firmy i o víkendu v běžných denních hodinách (rozhodnutí zakladatele 3. 11. 2026
 * k review #186: „podle mě v normalnich hodinach o vikendu poslat pripominku je ok“). Platí pro
 * připomínku termínu, jejíž lhůta může padnout na sobotu firmy, která v sobotu pracuje, a pro
 * potvrzení termínu zákazníkovi (zakladatel 9. 11. 2026: „Jako připomínka (Recommended)“, #673).
 *
 * - Sobota a neděle, které okno firmy nemá (nenastavené), dostanou výchozí denní hodiny okna
 *   (8–18). Den, který si řemeslník nastavil sám (třeba sobota 9–12), platí, jak je.
 * - Víkendový den, který řemeslník výslovně zakázal (`6 => []`), platí taky. Bára se ho ale
 *   zeptá, jestli zákaz platí i pro připomínky termínů (zakladatel 3. 11. 2026, review #186
 *   kolo 4: „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na tyhle veci atd.
 *   privilegia davame vpodstate na vse“); s jeho „smí“ dostane i ten den 8–18.
 * - Svátky okno dál vynechá a vypnuté zahajování zůstane vypnuté.
 *
 * Výchozí hodiny 8–18 a svátky jsou moje rozhodnutí (implementace).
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

        return WorkingHours::fromArray($company->timezone, self::off($week) ? $week : self::filled($week, self::allowed() === true));
    }

    public function wider(Company $company): ?Widening
    {
        $week = InitiationWindow::of($company)->toArray();

        if (self::off($week) || self::allowed() !== null) {
            return null;
        }
        $wider = self::filled($week, true);

        return $wider === self::filled($week, false) ? null : new Widening(WorkingHours::fromArray($company->timezone, $wider), WeekendQuestion::NAME);
    }

    /**
     * Víkend doplněný denními hodinami: nenastavené dny vždy, výslovně zakázané jen s `$forbiddenToo`.
     *
     * @param  array<int, list<array{string, string}>>  $week
     * @return array<int, list<array{string, string}>>
     */
    private static function filled(array $week, bool $forbiddenToo): array
    {
        foreach (self::WEEKEND as $day) {
            if (! array_key_exists($day, $week) || ($forbiddenToo && $week[$day] === [])) {
                $week[$day] = InitiationWindow::DAYTIME;
            }
        }

        return $week;
    }

    /**
     * Řemeslník zahajování vypnul: žádný den nemá úsek.
     *
     * @param  array<int, list<array{string, string}>>  $week
     */
    private static function off(array $week): bool
    {
        return array_merge(...array_values($week)) === [];
    }

    /** Odpověď řemeslníka na otázku o připomínkách o víkendu; `null` = ještě neodpověděl. */
    private static function allowed(): ?bool
    {
        return OutboundSettings::query()->first()?->weekend_reminders;
    }
}
