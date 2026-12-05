<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Appointments;

use App\Domain\Actions\Risk\AutonomyLevel;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Oblast termínů: šablona, která zákazníkovi slibuje termín nebo jeho potvrzení (potvrzený termín, „ozvu se do …“).
 * Na potvrzení, dokud řemeslník oblast nepovolí (#227 ticket: samostatnost `appointments` = `ask` / `do_and_tell`).
 */
final readonly class AppointmentsArea implements ConfirmUntilGranted, TemplateArea
{
    public const string NAME = 'appointments';

    public function name(): string
    {
        return self::NAME;
    }

    public function about(): string
    {
        return 'o termínech';
    }

    public function markers(): array
    {
        return [InAppointmentsArea::class];
    }

    /**
     * Udělá a dá vědět (zakladatel 5. 12. 2026: „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE BUDE POTVRZENI“; termín
     * z volných časů „Sama všude (Doporučeno)“, výchozí stav každé nové firmy, #1791).
     */
    public function defaultLevel(): AutonomyLevel
    {
        return AutonomyLevel::DoAndTell;
    }
}
