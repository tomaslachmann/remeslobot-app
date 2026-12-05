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
use App\Domain\Appointments\AppointmentCustomer;
use App\Domain\Appointments\AppointmentJob;

/**
 * Řemeslník vrací termín zapsaný omylem, o kterém zákazník neví (#1602, story #1597 UC-4; zakladatel 25. 11. 2026:
 * „Sama na výslovný pokyn (Doporučeno)“, zapíše hned a v deníku zůstane krok, který jde vrátit): domluvený termín
 * zapsaný z jeho věty (#1598) se zruší, nabídka, ke které zákazníkovi nic neodešlo, se uvolní. Zákazník nic nedostane.
 * Přechod i hranice jsou tytéž jako u zrušení se zprávou ({@see CancelForTradesman::end()}); liší se jen třídou rizika.
 *
 * Jen strana řemeslníka: řemeslník sám, nebo Bára na jeho výslovný pokyn ({@see Actor::assistantFor()}), takže volná
 * za uživatele ({@see FreeForUser}) jako zápis domluveného termínu ({@see RecordAgreedAppointment}). Zákazník ani Bára
 * v jeho rozhovoru tudy nejdou, ani s povolením oblasti (`CustomerNever` u brány a {@see RecordAgreedAppointment::TRADESMAN_ONLY}
 * tady pro aktéra bez brány). Jestli o termínu zákazník ví, posoudí model z rozhovoru (ADR 0041); kód hlídá stranu,
 * stav a začátek.
 */
final readonly class CancelMistakenAppointment implements ConcernsCustomer, ConcernsJob, CustomerNever, ExpectsVersion, FreeForUser
{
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
     * @throws Rejection `tradesman_side_only` a odmítnutí {@see CancelForTradesman::end()}
     */
    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser()) {
            throw new Rejection(RecordAgreedAppointment::TRADESMAN_ONLY, 'Termín zapsaný omylem vrací jen řemeslník, nebo Bára na jeho pokyn.');
        }

        return CancelForTradesman::end($context, $this->appointmentId, $this->expectedVersion);
    }
}
