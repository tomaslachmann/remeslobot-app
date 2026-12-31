<?php

namespace App\Domain\Proposals\Commands\ConfirmAppointment\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\Confirmations\ConfirmationDelivery;
use App\Domain\Appointments\Confirmations\ConfirmationKey;
use App\Domain\Appointments\Confirmations\ToldCustomer;
use App\Domain\Appointments\Confirmations\UndeliveredConfirmation;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Appointments\Events\AppointmentRequested;
use App\Domain\Appointments\Notices\AppointmentNoticeOnce;
use App\Domain\Appointments\Notices\NoticedAppointment;
use App\Domain\Appointments\Notices\NoticedAppointments;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Proposals\Informing\About;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\Returned\ReturnedChange;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rules\Authorization\Consent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Termín, jehož přesun padl: původní čas platí dál, ale potvrzení zákazníkovi se kvůli přesunu stáhlo (#2449, výjimka
 * termínu v ADR 0050). Zakladatel 25. 12. 2026: „Potvrdit čtvrtek rovnou (Doporučeno)“. Rozhoduje dohoda o termínech stejně jako u potvrzení z myšlení:
 * povolí-li je, odejde nové potvrzení stejnou cestou jako první ({@see ConfirmationDelivery}) a řemeslník se to dozví;
 * jinak se Bára zeptá ({@see ReturnedMessageQuestion}).
 *
 * Zákazníkovi, který termín od poslední domluvy už slyšel jinak, nejde nic. Komu Bára psát nesmí („mluvím jen já“, dohoda
 * „nikdy nezahajuj“), nebo komu už termín začal, tomu potvrzení neodejde a řemeslník se dozví, že o termínu neví.
 *
 * Služby si bere až při použití: registr věcí drží příkazy návrhů celý běh workeru a okna zpráv sahají na svátky, scoped
 * službu (`TurnToolsGraphTest`).
 */
final readonly class ReturnedAppointment implements ReturnedMatter
{
    /** Oznámení po odeslání; doplní začátek termínu do věty a jméno zákazníka v závorce. */
    public const string CONFIRMED = 'Termín %s%s platí dál, zákazníkovi ho potvrdím.';

    /** Otázka bez povolení dohodou; doplní totéž. */
    public const string QUESTION = 'Termín %s%s platí dál, ale zákazník to ode mě ještě neví. Mám mu ho potvrdit?';

    public function __construct(private ReturnedMessageQuestion $question) {}

    public function name(): string
    {
        return Appointment::AGGREGATE;
    }

    /**
     * Přesun, který navrhl řemeslník (nebo Bára za něj), padl: vrátil se původní termín. Kdo přesun založil, říká jeho
     * první žádost: na zákazníka čeká přesun, který navrhla druhá strana. Poslední žádost to neříká, zákazník mohl
     * odpovědět jiným časem a řemeslník ho odmítnout, ale potvrzení se stáhlo kvůli návrhu řemeslníka (review #2458 S1).
     *
     * Přesun, který založil zákazník, sem nepatří: původní termín zná, sám ho chtěl přesunout, a že platí dál, mu po
     * žádosti z rozhovoru říká šablona `original_appointment_stands` (#1605).
     */
    public function returnedBy(StoredEvent $event): ?string
    {
        if (! $event->is(AppointmentReleased::class)) {
            return null;
        }
        $original = Appointment::query()->find($event->aggregateId)?->replaces_appointment_id;
        $founding = $original === null ? null : app(EventLog::class)->matching(AppointmentRequested::class, aggregateId: $event->aggregateId, limit: 1)[0] ?? null;

        return ($founding?->payload['state'] ?? null) === AppointmentState::AwaitingCustomer->value ? $original : null;
    }

    /** Jen poslední potvrzení termínu: když po staženém vzniklo další, platí to, co se stalo s ním (odešlo, řemeslník ho vrátil). */
    public function messages(Builder $stopped, string $matterId): Builder
    {
        $latest = RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('template', AppointmentConfirmedTemplate::NAME)
            ->where('idempotency_key', 'ilike', '%'.$matterId.'%')->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $stopped->whereKey($latest);
    }

    /** Potvrzení termínu na dotaz neodpovídá, zahajuje ho Bára. */
    public function answers(RoomMessage $message): bool
    {
        return false;
    }

    public function settle(RoomMessage $message, ReturnedChange $change): void
    {
        $matterId = $change->matterId;
        $appointment = Appointment::query()->findOrFail($matterId);
        $roomId = JobCustomerRoom::of($appointment->job_id);
        if ($roomId !== null && ToldCustomer::sinceAgreed(app(EventLog::class), $roomId, $matterId)) {
            return;
        }
        if ($roomId === null || $appointment->startsAt() <= now() || self::forbidden($message, $roomId)) {
            app(UndeliveredConfirmation::class)->tell($message->company_id, $matterId);

            return;
        }
        // Dohoda mohla potvrzení povolit, až když otázka čekala: pošle ho odpověď na ni, jinak by odešlo dvakrát (review #2458 S2).
        if ($this->question->waits($message)) {
            return;
        }
        if (! self::granted($message->company_id, $appointment, $roomId)) {
            $noticed = app(NoticedAppointments::class)->of($matterId);
            if ($noticed !== null) {
                $this->question->ask($message, self::sentence(self::QUESTION, $noticed), $change);
            }

            return;
        }
        if (app(ConfirmationDelivery::class)->send($message->company_id, $appointment, $roomId, ConfirmationKey::after($matterId, $change->key), Consent::Agreement)) {
            app(AppointmentNoticeOnce::class)->raise($message->company_id, $matterId, "appointment:{$matterId}:confirmation_returned:{$change->key}", About::areaOf(AcceptOfferedTime::class), fn (NoticedAppointment $noticed): string => self::sentence(self::CONFIRMED, $noticed));
        }
    }

    /** O padlém přesunu Bára větu z karty neskládá, řekne ho oznámení nebo otázka. */
    public function note(RoomMessage $message): string
    {
        return '';
    }

    /** Zakázal řemeslník Báře tomuhle zákazníkovi psát? Pak se neptá, jestli psát: řekne mu, že zákazník o termínu neví. */
    private static function forbidden(RoomMessage $message, string $roomId): bool
    {
        return RoomCustomer::silent($roomId) || CustomerStop::forbidding($message, app(MessageOrigins::class)->of(InitiatedBy::Assistant)) !== null;
    }

    /** Povoluje dohoda o termínech potvrzení, které by odešlo? Tentýž úkon, jaký pak posoudí fronta. */
    private static function granted(string $companyId, Appointment $appointment, string $roomId): bool
    {
        $area = app(MessageTemplates::class)->get(AppointmentConfirmedTemplate::NAME)->area();
        $act = app(MessageActs::class)->initiated($roomId, [], AppointmentConfirmedTemplate::NAME, null, Job::ref($appointment->job_id), ownText: false);

        return $area !== null && app(RiskPolicy::class)->decideFor(Actor::assistant($companyId), $area, $act->targets, $act->effect)->granted;
    }

    private static function sentence(string $text, NoticedAppointment $noticed): string
    {
        return sprintf($text, $noticed->start, $noticed->customer === null ? '' : " ({$noticed->customer})");
    }
}
