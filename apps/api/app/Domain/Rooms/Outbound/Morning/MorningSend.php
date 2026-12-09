<?php

namespace App\Domain\Rooms\Outbound\Morning;

use App\Domain\Actions\Rejection;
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
            // Jedno čtení hodin (#756 A5): noc i ráno ze stejného okamžiku i mimo výpis.
            $now = $this->now();

            return $this->isNight($company, $now) ? $this->quietHours->opensAt($company, $now, $this->windows->get($window)->of($company)) : null;
        });
    }

    /** {@see self::at()} pro firmu `$companyId` (třeba firmu karty); ve výpisu se firma čte jednou. */
    public function forCompany(string $companyId, string $window): ?CarbonImmutable
    {
        return $this->at(self::company($companyId), $window);
    }

    /**
     * Počká zpráva zákazníkovi, kterou karta pošle jako následek svého úkonu (nabídka času, zrušení termínu, faktura)
     * a u které nikdo nevybíral mezi „Poslat“ a „Ráno v …“, na ráno jako po volbě „Ráno v …“ (`waitsForWindow`)?
     * Jediné místo toho pravidla (zakladatel 9. 12. 2026: „Jen v noci 22–6 (Doporučeno)“, „Stejně jako ‚Ráno v …‘
     * (Doporučeno)“, „Ano, stejné pravidlo (Doporučeno)“): spouští ho jen noční zeď ({@see QuietHours::wall()}),
     * večer v 19:30 zpráva odejde hned; ráno je začátek okna zpráv firmy `$window` ({@see self::at()}). Platí i pro
     * kartu, kterou schválila dohoda. Karta se vyřídí hned, čeká jen odeslání.
     *
     * TODO (ticket zatím není, orchestrátor o tom ví): firma, která okno zpráv vypnula, ráno nemá ({@see self::at()}
     * je `null`), takže zpráva odejde hned i v noci. Podržet ji aspoň do konce zdi (6:00) zařazení neumí: s
     * `waitsForWindow` počítá s oknem zprávy a vypnuté okno odmítne `initiation_closed`, které by kartu (krok řetězu)
     * shodilo. Chce to vlastní cíl držení.
     */
    public function holdsFollowUp(string $companyId, string $window): bool
    {
        return $this->forCompany($companyId, $window) !== null;
    }

    /**
     * Je u firmy `$companyId` noc, kdy se volba „Ráno v …“ nabízí (mimo zeď 06:00–22:00)? Levná otázka předem:
     * přes den modul nemusí číst nic dalšího. Ve výpisu jednou.
     */
    public function night(string $companyId): bool
    {
        return $this->isNight(self::company($companyId), $this->now());
    }

    /**
     * Odmítne volbu „Ráno v …“, když firma `$companyId` okno zpráv `$window` vypnula a zpráva by nikdy neodešla:
     * hned při odpovědi, stejným odmítnutím jako zařazení zprávy ({@see QuietHours::initiationClosed()}).
     *
     * @throws Rejection `initiation_closed`
     */
    public function ensureOpen(string $companyId, string $window): void
    {
        $company = self::company($companyId);
        if ($this->quietHours->opensAt($company, $this->now(), $this->windows->get($window)->of($company)) === null) {
            throw QuietHours::initiationClosed();
        }
    }

    private function isNight(Company $company, CarbonImmutable $now): bool
    {
        return ScopedMemo::remember(self::class.":night:{$company->id}", function () use ($company, $now): bool {
            $wallOpens = QuietHours::wall($company)->nextOpening($now, new NoHolidays);

            return $wallOpens !== null && ! $wallOpens->equalTo($now);
        });
    }

    /** Hodiny databáze jako zařazení zprávy (#756 A5); ve výpisu jedno „teď“ pro všechny karty. */
    private function now(): CarbonImmutable
    {
        return ScopedMemo::remember(self::class.':now', fn (): CarbonImmutable => $this->timeline->clock());
    }

    private static function company(string $companyId): Company
    {
        return ScopedMemo::remember(Company::class.":{$companyId}", fn (): Company => Company::query()->findOrFail($companyId));
    }
}
