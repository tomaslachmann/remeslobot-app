<?php

namespace App\Domain\Rooms\Outbound\Windows\Company;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use App\Domain\Rooms\Outbound\Windows\Widening;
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

    /** Okno firmy mění jen řemeslník sám (`SetInitiationWindow`), parťák se na ně neptá. */
    public function wider(Company $company): ?Widening
    {
        return null;
    }
}
