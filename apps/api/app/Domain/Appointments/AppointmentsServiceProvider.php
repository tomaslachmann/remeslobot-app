<?php

namespace App\Domain\Appointments;

use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Appointments\Calendar\StoredAppointments;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Consumers\CustomerConfirmations;
use App\Domain\Appointments\Consumers\LostCollisions;
use App\Domain\Appointments\Consumers\OrphanedReschedules;
use App\Domain\Appointments\Consumers\StaleQuestions;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Appointments\Consumers\UndeliveredConfirmations;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Events\AppointmentAgreed;
use App\Domain\Appointments\Events\AppointmentCancelled;
use App\Domain\Appointments\Events\AppointmentEnded;
use App\Domain\Appointments\Events\AppointmentHoldExpiring;
use App\Domain\Appointments\Events\AppointmentHoldExtended;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Events\AppointmentUnconfirmed;
use App\Domain\Appointments\Internal\TimersCommand;
use App\Domain\Appointments\Kinds\AppointmentKinds;
use App\Domain\Appointments\Kinds\KindRule;
use App\Domain\Appointments\Kinds\Survey\SurveyRule;
use App\Domain\Appointments\Kinds\Work\WorkRule;
use App\Domain\Appointments\Limits\AssistantNeverConfirms\AssistantNeverConfirms;
use App\Domain\Appointments\Notices\SkippedChangeNotice;
use App\Domain\Appointments\Parties\Assistant\AssistantParty;
use App\Domain\Appointments\Parties\Customer\CustomerLinkParty;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Appointments\Parties\System\SystemParty;
use App\Domain\Appointments\Parties\Tradesman\TradesmanParty;
use App\Domain\Appointments\PersonErasure\AppointmentsErasureStep;
use App\Domain\Appointments\Rechecks\SlotsStillFree\SlotsStillFreeRecheck;
use App\Domain\Appointments\Rechecks\StillAgreed\StillAgreedRecheck;
use App\Domain\Appointments\Rechecks\StillAwaiting\StillAwaitingRecheck;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Releases\UnconfirmedRelease;
use App\Domain\Appointments\Releases\UnconfirmedTwoSlotsTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Timers\AppointmentTimers;
use App\Domain\Appointments\Timers\EndAppointment\EndAppointment;
use App\Domain\Appointments\Timers\EscalateUnconfirmed\EscalateUnconfirmed;
use App\Domain\Appointments\Timers\ExpireHold\ExpireHold;
use App\Domain\Appointments\Timers\HoldExpiring\HoldExpiring;
use App\Domain\Appointments\Timers\ReleaseUnconfirmed\ReleaseUnconfirmed;
use App\Domain\Appointments\Timers\Timer;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Calendar\Sources\AppointmentSource;
use App\Domain\Events\EventsServiceProvider;
use App\Domain\People\PeopleServiceProvider;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Domain\Rules\RulesServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Modul termínů (#27): druhy termínu, aktéři a časovače jako moduly v registrech, pevné
 * hranice parťáka, typy událostí, konzumenti (otázky řemeslníkovi, potvrzení termínu zákazníkovi,
 * uvolnění přesunu se zrušeným původním a prohraných podržení), přeověření zpráv k termínům a zdroj termínů pro kalendář.
 * Připomínku zákazníkovi i oznámení řemeslníkovi o změnách posílá myšlení (#231). Nový druh, aktér nebo časovač = nový modul a registrace tady.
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
        $this->app->tag([ExpireHold::class, HoldExpiring::class, EscalateUnconfirmed::class, ReleaseUnconfirmed::class, EndAppointment::class], self::TIMERS);
        AppointmentKinds::bind($this->app, self::KINDS);
        Parties::bind($this->app, self::PARTIES);
        $this->app->tag([UnconfirmedRelease::class], RulesServiceProvider::ACTIVITIES);
        AppointmentTimers::bind($this->app, self::TIMERS);

        $this->app->bind(AppointmentSource::class, StoredAppointments::class);
        $this->app->tag([AssistantNeverConfirms::class], ActionsServiceProvider::HARD_LIMITS);

        $this->app->tag([
            AppointmentRequested::class, AppointmentAgreed::class, AppointmentReleased::class,
            AppointmentCancelled::class, AppointmentHoldExpiring::class, AppointmentEnded::class, AppointmentUnconfirmed::class,
            AppointmentHoldExtended::class,
        ], EventsServiceProvider::TYPES);
        $this->app->tag([
            UnconfirmedAppointments::class, StaleQuestions::class,
            OrphanedReschedules::class, LostCollisions::class, CustomerConfirmations::class, UndeliveredConfirmations::class,
        ], EventsServiceProvider::CONSUMERS);
        // Změnu termínu oznámí myšlení; jen podnět, ke kterému myšlení nedojde, oznámí kód (review #1344 S1).
        $this->app->tag([SkippedChangeNotice::class], EventsServiceProvider::SKIPPED_CUE_COVERS);
        $this->app->tag([AppointmentsErasureStep::class], PeopleServiceProvider::ERASURE_STEPS);
        $this->app->tag([StillAgreedRecheck::class, StillAwaitingRecheck::class, SlotsStillFreeRecheck::class], RoomsServiceProvider::RECHECKS);
        // Šablony zpráv k termínům jsou moduly registru odchozích zpráv (#215).
        $this->app->tag([
            ReminderTemplate::class, AppointmentConfirmedTemplate::class, StillConfirmingTemplate::class,
            ApologyTwoSlotsTemplate::class, ApologyNoSlotsTemplate::class, UnconfirmedTwoSlotsTemplate::class, TomorrowConfirmTemplate::class,
        ], RoomsServiceProvider::TEMPLATES);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([TimersCommand::class]);
        }
    }
}
