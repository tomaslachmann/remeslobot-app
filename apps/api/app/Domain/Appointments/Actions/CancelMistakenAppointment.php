<?php

namespace App\Domain\Appointments\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsJob;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;
use App\Domain\Appointments\Confirmations\AgreedOutsideApp;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Rooms\Outbound\ReachableRoom;

/**
 * Řemeslník vrací termín zapsaný omylem, o kterém zákazník neví (#1602, story #1597 UC-4; zakladatel 25. 11. 2026:
 * „Sama na výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok): termín se zruší (domluvený) nebo uvolní
 * (nabídka), zákazník nic nedostane. Přechod i hranice stavu a začátku jsou tytéž jako u zrušení se zprávou
 * ({@see CancelForTradesman::end()}).
 *
 * Že zákazník o termínu neví, model netvrdí, musí to jít doložit ze záznamů (review #1792 S1; brána rozhoduje podle
 * typu, ne podle argumentu modelu). Akce pustí jen: domluvený termín, který řemeslník zapsal jako domluvený mimo
 * aplikaci (jediná definice {@see AgreedOutsideApp}, aplikace zákazníkovi potvrzení neposlala), nebo termín zákazníka,
 * kterému teď není kudy napsat ({@see ReachableRoom}), takže zprávu stejně dostat nemůže. Nabídka čekající na zákazníka
 * bez zprávy jde jen v druhém případě: že zpráva s nabídkou neodešla, ze záznamů termínu doložit nejde (vyhodnocení
 * v PR #1792). Jinak `customer_knows`: zrušení musí jít kartou se zprávou ({@see CancelForTradesman}).
 *
 * Jen strana řemeslníka: řemeslník sám, nebo Bára na jeho výslovný pokyn ({@see Actor::assistantFor()}), takže volná
 * za uživatele ({@see FreeForUser}) jako zápis domluveného termínu ({@see RecordAgreedAppointment}). Zákazník ani Bára
 * v jeho rozhovoru tudy nejdou (`CustomerNever` u brány a {@see RecordAgreedAppointment::TRADESMAN_ONLY} pro aktéra bez brány).
 */
final readonly class CancelMistakenAppointment implements ConcernsCustomer, ConcernsJob, CustomerNever, ExpectsVersion, FreeForUser
{
    /** Zákazník o termínu může vědět: zrušit jde jen se zprávou. */
    public const string CUSTOMER_KNOWS = 'customer_knows';

    public function __construct(
        public string $appointmentId,
        public int $expectedVersion,
    ) {}

    public function customerId(): string
    {
        return AppointmentCustomer::ofAppointment($this->appointmentId);
    }

    public function jobId(): string
    {
        return AppointmentJob::ofAppointment($this->appointmentId);
    }

    /**
     * @return array{appointment_id: string, state: string, version: int, starts_unix: int, ends_unix: int}
     *
     * @throws Rejection `tradesman_side_only`, `customer_knows` a odmítnutí {@see CancelForTradesman::end()}
     */
    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser()) {
            throw new Rejection(RecordAgreedAppointment::TRADESMAN_ONLY, 'Termín zapsaný omylem vrací jen řemeslník, nebo Bára na jeho pokyn.');
        }

        return CancelForTradesman::end($context, $this->appointmentId, $this->expectedVersion, self::unknownToCustomer(...));
    }

    /** @throws Rejection `customer_knows`, když nejde doložit, že zákazník o termínu neví */
    private static function unknownToCustomer(Appointment $appointment): void
    {
        $outside = $appointment->state === AppointmentState::Agreed && app(AgreedOutsideApp::class)->of($appointment->id);
        if (! $outside && app(ReachableRoom::class)->of(JobCustomer::of($appointment->job_id)) !== null) {
            throw new Rejection(self::CUSTOMER_KNOWS, 'O termínu zákazník může vědět, zrušit ho jde jen se zprávou.');
        }
    }
}
