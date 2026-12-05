<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Appointments;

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
}
