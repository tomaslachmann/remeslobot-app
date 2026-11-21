<?php

namespace App\Domain\Rooms\Outbound\Morning;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Memo\ScopedMemo;
use App\Support\Time\NoHolidays;
use Carbon\CarbonImmutable;

/**
 * Volba „Ráno v …“ (#465): v noci řemeslník místo „Poslat“ zvolí, že zpráva počká na začátek okna
 * zpráv firmy jako držená tichými hodinami (`held_until`), a do té doby ji jde vrátit. Nabízí ji
 * „Píšu sám“ (rozhodnutí zakladatele 16. 11. 2026, varianta B) i schválení karty se zprávou
 * zákazníkovi, odpovědi i „Poslat znovu?“ (rozhodnutí zakladatele 9. 11. 2026: „Ano, nabídnout i u karet“). Jediné místo
 * výpočtu, kdy by taková zpráva odešla; čekání samo drží zařazení zprávy (`waitsForWindow`).
 */
final readonly class MorningSend
{
    public function __construct(
        private QuietHours $quietHours,
        private MessageWindows $windows,
        private RoomTimeline $timeline,
    ) {}

    /**
     * Kdy by teď zpráva s oknem `$window` ({@see MessageWindow}) a volbou „Ráno v …“ odešla: začátek
     * okna zpráv firmy ve zdi. Volba je jen v noci, mimo zeď 06:00–22:00 času firmy
     * ({@see QuietHours::wall()}); přes den `null`. `null` i když firma okno zpráv vypnula, ráno pak
     * není kdy. Firma je z aktivního kontextu. Ve výpisu ({@see ScopedMemo::run()}) se počítá jednou pro všechny
     * karty firmy se stejným oknem, se stejným „teď“.
     */
    public function at(Company $company, string $window): ?CarbonImmutable
    {
        return ScopedMemo::remember(self::class.":{$company->id}:{$window}", function () use ($company, $window): ?CarbonImmutable {
            // Hodiny databáze jako zařazení zprávy (#756 A5).
            $now = $this->timeline->clock();
            $wallOpens = QuietHours::wall($company)->nextOpening($now, new NoHolidays);
            if ($wallOpens === null || $wallOpens->equalTo($now)) {
                return null;
            }

            return $this->quietHours->opensAt($company, $now, $this->windows->get($window)->of($company));
        });
    }

    /** {@see self::at()} pro firmu `$companyId` (třeba firmu karty); ve výpisu se firma čte jednou. */
    public function forCompany(string $companyId, string $window): ?CarbonImmutable
    {
        return $this->at(self::company($companyId), $window);
    }

    /**
     * Firma `$companyId` okno zpráv `$window` vypnula, takže zpráva s volbou „Ráno v …“ by nikdy neodešla:
     * volbu je třeba odmítnout hned (`initiation_closed`), jako to dělá zařazení zprávy.
     */
    public function closed(string $companyId, string $window): bool
    {
        $company = self::company($companyId);

        return $this->quietHours->opensAt($company, $this->timeline->clock(), $this->windows->get($window)->of($company)) === null;
    }

    private static function company(string $companyId): Company
    {
        return ScopedMemo::remember(Company::class.":{$companyId}", fn (): Company => Company::query()->findOrFail($companyId));
    }
}
