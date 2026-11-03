<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Consumers\CustomerReminders;
use App\Domain\Appointments\Consumers\LostCollisions;
use App\Domain\Appointments\Consumers\OrphanedReschedules;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\Consumers\TradesmanNotices;
use App\Domain\Appointments\Consumers\TradesmanQuestions;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentHoldExtended;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentReminded;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\TimersCommand;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Appointments\Kinds\Survey\SurveyRule;
use App\Domain\Appointments\Kinds\Work\WorkRule;
use App\Domain\Appointments\Limits\AssistantLeavesCollisions\AssistantLeavesCollisions;
use App\Domain\Appointments\Limits\AssistantNeverConfirms\AssistantNeverConfirms;
use App\Domain\Appointments\Limits\AssistantSurveysOnly\AssistantSurveysOnly;
use App\Domain\Appointments\Parties\Assistant\AssistantParty;
use App\Domain\Appointments\Parties\Customer\CustomerLinkParty;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Parties\System\SystemParty;
use App\Domain\Appointments\Parties\Tradesman\TradesmanParty;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\ExpireHold\ExpireHold;
use App\Domain\Appointments\Timers\ReleaseUnconfirmed\ReleaseUnconfirmed;
use App\Domain\Appointments\Timers\RemindCustomer\RemindCustomer;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Events\EventsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul termínů (#27): druhy termínu, aktéři a časovače jako moduly v registrech, pevné
 * hranice parťáka, typy událostí, konzumenti (otázky a oznámení řemeslníkovi, připomínka
 * zákazníkovi, uvolnění přesunu se zrušeným původním a prohraných podržení) a zdroj termínů pro kalendář. Nový druh, aktér nebo časovač = nový modul
 * a registrace tady.
 */
final class AppointmentsServiceProvider extends ServiceProvider
{
    /** Pravidla druhů termínu ({@see KindRule}). */
    public const string KINDS = 'appointments.kinds';

    /** Aktéři termínu podle `ActorKind` ({@see Party}). */
    public const string PARTIES = 'appointments.parties';

    /** Časovače termínu ({@see Timer}). */
    public const string TIMERS = 'appointments.timers';

    public function register(): void
    {
        $this->app->tag([SurveyRule::class, WorkRule::class], self::KINDS);
        $this->app->tag([TradesmanParty::class, CustomerLinkParty::class, AssistantParty::class, SystemParty::class], self::PARTIES);
        $this->app->tag([ExpireHold::class, RemindCustomer::class, EscalateUnconfirmed::class, ReleaseUnconfirmed::class], self::TIMERS);
        AppointmentKinds::bind($this->app, self::KINDS);
        Parties::bind($this->app, self::PARTIES);
        AppointmentTimers::bind($this->app, self::TIMERS);

        $this->app->bind(AppointmentSource::class, StoredAppointments::class);
        $this->app->tag([AssistantSurveysOnly::class, AssistantNeverConfirms::class, AssistantLeavesCollisions::class], ActionsServiceProvider::HARD_LIMITS);

        $this->app->tag([
            AppointmentRequested::class, AppointmentAgreed::class, AppointmentReleased::class,
            AppointmentCancelled::class, AppointmentReminded::class, AppointmentUnconfirmed::class,
            AppointmentHoldExtended::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([
            TradesmanQuestions::class, TradesmanNotices::class, CustomerReminders::class, StaleQuestions::class,
            OrphanedReschedules::class, LostCollisions::class,
        ], EventsServiceProvider::CONSUMERS);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TimersCommand::class]);
        }
    }
}
