<?php

namespace App\Domain\Appointments\Timers\HoldExpiring;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentHoldExpiring;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use App\Domain\Rooms\Outbound\Windows\Weekends\WeekendWindow;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Lhůta termínu čekajícího na zákazníka se blíží (#229): časovač jen zapíše událost
 * `appointment.hold_expiring` a zprávu neposílá. Událost je podnět myšlení: jestli a kdy zákazníkovi
 * termín připomenout, rozhodne Bára (#231, zakladatel 18. 11. 2026: „Rozhoduje Bára myšlením“) a připomínka
 * jde odchozími zprávami jako zahájená parťákem (tiché hodiny i zeď 22:00–06:00 hlídá #36). Pak čeká
 * lhůta, která končí nejpozději začátkem termínu.
 *
 * Kdy: 3 hodiny před lhůtou (ráno v den lhůty v 9:00; čas je moje rozhodnutí (implementace)
 * z #27). Když mezi tím okamžikem a lhůtou okno připomínky ani jednou neotevře (lhůta brzy
 * ráno, třeba začátkem termínu), přijde událost na začátku posledního otevřeného okna před
 * lhůtou, aby připomínka v něm ještě mohla odejít (rozhodnutí zakladatele 3. 11. 2026 k #195,
 * provádí #231; pravidlo pro čas události zvolil zadavatel #229 8. 11. 2026). Když okamžik
 * připomínky v čase plánování už nastal (nabídka na dnešek, poslední okno začalo už před nabídkou),
 * připomínka se nedělá: zákazník nabídku dostal právě teď a připomínat ji hned by bylo dotírání.
 * Časovač pak doběhne ve lhůtě a jen naplánuje eskalaci, bez události a podnětu (rozhodnutí
 * manažera 8. 11. 2026 k review #684, B1 a nabídka na dnešek).
 *
 * Volnou dohodu s řemeslníkem („připomínej jen dopoledne“, druh `free`, #261) kód nečte (ADR 0041),
 * časovač proto počítá jen z lhůty. Myšlení dohody vidí ve složce a připomínku podle nich může
 * posunout (`revisit_at`) nebo vynechat.
 */
final readonly class HoldExpiring implements Timer
{
    public const string NAME = 'hold_expiring';

    /** Okno připomínky (i o víkendu v denních hodinách); stejné má šablona připomínky `confirm_reminder`. */
    public const string WINDOW = WeekendWindow::NAME;

    private const int HOURS_BEFORE_DEADLINE = 3;

    public function name(): string
    {
        return self::NAME;
    }

    public function startsIn(): AppointmentState
    {
        return AppointmentState::AwaitingCustomer;
    }

    public function dueAt(Appointment $appointment): CarbonImmutable
    {
        $deadline = $appointment->hold_expires_at ?? CarbonImmutable::now();
        $moment = self::reminderMoment($deadline);

        return $moment > CarbonImmutable::now() ? $moment : $deadline;
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $now = CarbonImmutable::now();
        // Po výpadku plánovače, kdy lhůta (a s ní začátek termínu) už uplynula, událost nevznikne:
        // připomínka by přišla pozdě a hned za ní otázka řemeslníkovi (review #185, L4).
        // Totéž, když okno do lhůty už neotevře: připomínka by nestihla odejít (review #684, B1).
        $deadline = $appointment->hold_expires_at;
        $company = Company::current();
        $late = $deadline === null || $now >= $deadline || ! self::opensBefore($company, $now, $deadline, self::window($company));
        // `reminded_at` je čas zápisu podnětu, ne odeslané připomínky: tu posílá myšlení (#231); název sloupce zůstává.
        $appointment->fill(['reminded_at' => $late ? null : $now]);
        AppointmentRecords::schedule($appointment, app(AppointmentTimers::class)->get(EscalateUnconfirmed::NAME));
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        if (! $late) {
            $context->record(AppointmentHoldExpiring::class, $appointment->id, ['job_id' => $appointment->job_id]);
        }
    }

    /** 3 hodiny před lhůtou, a když okno do lhůty neotevře, začátek posledního okna před ní. */
    private static function reminderMoment(CarbonImmutable $deadline): CarbonImmutable
    {
        $at = $deadline->subHours(self::HOURS_BEFORE_DEADLINE);
        $company = Company::current();
        $window = self::window($company);

        if (self::opensBefore($company, $at, $deadline, $window)) {
            return $at;
        }

        return app(QuietHours::class)->lastOpeningBefore($company, $at, $window) ?? $at;
    }

    private static function window(Company $company): WorkingHours
    {
        return app(MessageWindows::class)->get(self::WINDOW)->of($company);
    }

    /** Otevře okno připomínky od `$from` ještě před lhůtou? */
    private static function opensBefore(Company $company, CarbonImmutable $from, CarbonImmutable $deadline, WorkingHours $window): bool
    {
        $opens = app(QuietHours::class)->opensAt($company, $from, $window);

        return $opens !== null && $opens < $deadline;
    }
}
