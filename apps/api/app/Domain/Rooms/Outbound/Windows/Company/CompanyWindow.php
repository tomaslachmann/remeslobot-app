<?php

namespace App\Domain\Rooms\Outbound\Windows\Company;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Support\Time\WorkingHours;

/**
 * Výchozí okno: nastavení firmy {@see InitiationWindow} (bez nastavení Po–Pá 8–18 bez svátků).
 */
final readonly class CompanyWindow implements MessageWindow
{
    public const string NAME = 'company';

    public function name(): string
    {
        return self::NAME;
    }

    public function of(Company $company): WorkingHours
    {
        return InitiationWindow::of($company);
    }
}
