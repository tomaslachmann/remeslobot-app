<?php

namespace App\Domain\Appointments\Timers\HoldExpiring;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Events\AppointmentHoldExpiring;
use App\Domain\Appointments\Internal\AppointmentRecords;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Windows\MessageWindows;
use Carbon\CarbonImmutable;

/**
 * Lhůta termínu čekajícího na zákazníka se blíží (#229): časovač jen zapíše událost
 * `appointment.hold_expiring` a zprávu neposílá. Připomínku zákazníkovi z ní do #231 dělá
 * dočasný konzument přes odchozí zprávy jako zahájenou parťákem (tiché hodiny i zeď 22:00–06:00
 * hlídá #36). Pak čeká lhůta, která končí nejpozději začátkem termínu.
 *
 * Kdy: 3 hodiny před lhůtou (ráno v den lhůty v 9:00; čas je moje rozhodnutí (implementace)
 * z #27). Když mezi tím okamžikem a lhůtou okno připomínky ani jednou neotevře (lhůta brzy
 * ráno, třeba začátkem termínu), přijde událost na začátku posledního otevřeného okna před
 * lhůtou, aby připomínka v něm ještě mohla odejít (rozhodnutí zakladatele 3. 11. 2026 k #195,
 * provádí #231; pravidlo pro čas události zvolil zadavatel #229 8. 11. 2026).
 *
 * TODO(#261): čas události má jít přebít volnou dohodou s řemeslníkem; dohody o termínech v kódu
 * zatím nejsou, časovač počítá jen z lhůty.
 */
final readonly class HoldExpiring implements Timer
{
    public const string NAME = 'hold_expiring';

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
        $at = $deadline->subHours(self::HOURS_BEFORE_DEADLINE);
        $company = Company::current();
        $window = app(MessageWindows::class)->get(ReminderTemplate::WINDOW)->of($company);
        $quiet = app(QuietHours::class);
        $opens = $quiet->opensAt($company, $at, $window);

        if ($opens !== null && $opens < $deadline) {
            return $at;
        }

        return $quiet->lastOpeningBefore($company, $at, $window) ?? $at;
    }

    public function fire(ActionContext $context, Appointment $appointment): void
    {
        $now = CarbonImmutable::now();
        // Po výpadku plánovače, kdy lhůta (a s ní začátek termínu) už uplynula, událost nevznikne:
        // připomínka by přišla pozdě a hned za ní otázka řemeslníkovi (review #185, L4).
        $late = $appointment->hold_expires_at === null || $now >= $appointment->hold_expires_at;
        $appointment->fill(['reminded_at' => $late ? null : $now]);
        AppointmentRecords::schedule($appointment, app(AppointmentTimers::class)->get(EscalateUnconfirmed::NAME));
        AggregateVersion::advance($appointment, $appointment->version);
        $appointment->save();
        if (! $late) {
            $context->record(AppointmentHoldExpiring::class, $appointment->id, ['job_id' => $appointment->job_id]);
        }
    }
}
