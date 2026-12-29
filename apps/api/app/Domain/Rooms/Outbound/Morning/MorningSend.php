<?php

namespace App\Domain\Rooms\Outbound\Morning;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\SendTime;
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
    /** Odmítnutí volby „Ráno v …“ u zprávy, která ráno už neplatí. */
    public const string TOO_LATE = 'Ráno by zpráva přišla pozdě. Pošli ji hned.';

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
     * večer v 19:30 zpráva odejde hned; ráno je začátek okna zpráv firmy `$window` ({@see self::at()}). Karta se vyřídí
     * hned, čeká jen odeslání. Pravidlo je pro kartu, kterou schválil řemeslník; zprávu z karty, kterou místo něj
     * vyřídila dohoda, drží doba zpráv vždycky ({@see SendTime}, {@see self::followUpAt()}).
     *
     * Rozhodnutý okraj (orchestrátor 9. 12. 2026): řemeslníkova zpráva u firmy s vypnutým oknem zpráv v noci nečeká, protože by
     * spadla na `initiation_closed`; odejde hned. Ráno taková firma nemá ({@see self::at()} je `null`) a zařazení
     * s `waitsForWindow` by vypnuté okno odmítlo, což by kartu (krok řetězu) shodilo.
     */
    public function holdsFollowUp(string $companyId, string $window): bool
    {
        return $this->forCompany($companyId, $window) !== null;
    }

    /**
     * Kdy odejde zpráva, kterou karta pošle jako následek svého úkonu; `null` = hned. Po řemeslníkovi platí noční pravidlo
     * ({@see self::holdsFollowUp()}), po dohodě (`$byAgreement`) nejbližší začátek doby zpráv i ve dne ({@see SendTime}).
     */
    public function followUpAt(string $companyId, string $window, bool $byAgreement): ?CarbonImmutable
    {
        if (! $byAgreement) {
            return $this->forCompany($companyId, $window);
        }
        $company = self::company($companyId);
        $now = $this->now();
        $opensAt = $this->quietHours->opensAt($company, $now, $this->windows->get($window)->of($company));

        return $opensAt !== null && $opensAt > $now ? $opensAt : null;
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
     * hned při odpovědi, stejným odmítnutím jako zařazení zprávy ({@see QuietHours::initiationClosed()}). Stejně tak,
     * když zpráva platí jen do `$validUntil` a ráno by přišla pozdě ({@see self::tooLate()}).
     *
     * @throws Rejection `initiation_closed`, nebo `invalid_answer` u zprávy, která ráno už neplatí
     */
    public function ensureOpen(string $companyId, string $window, ?CarbonImmutable $validUntil = null): void
    {
        $company = self::company($companyId);
        $opensAt = $this->quietHours->opensAt($company, $this->now(), $this->windows->get($window)->of($company)) ?? throw QuietHours::initiationClosed();
        if (self::tooLate($opensAt, $validUntil)) {
            throw new Rejection('invalid_answer', self::TOO_LATE);
        }
    }

    /** Přišla by zpráva s platností `$validUntil` ráno v `$at` pozdě? Fronta by ji po platnosti stáhla bez otázky. */
    public static function tooLate(CarbonImmutable $at, ?CarbonImmutable $validUntil): bool
    {
        return $validUntil !== null && $validUntil <= $at;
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
