<?php

namespace App\Domain\Proposals\Commands\SignOutDevice;

use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\WithdrawalReason;

/**
 * Čekající karta „Odhlásit zařízení …?“ se stáhla, protože se zařízení mezitím odhlásilo jinou cestou
 * ({@see WithdrawSignedOutDeviceCards}). Fakt výsledku `device_signed_out` řekne Báře, že zařízení už odhlášené je
 * (živá zkouška #2146 C4); kód větu za řemeslníka nepíše a o kartě Bára nemluví (ADR 0049 zásada 5).
 */
final readonly class DeviceSignedOutWithdrawal implements WithdrawalReason
{
    public const string NAME = 'device_signed_out';

    /** @var array{reason: string, facts: array<string, mixed>} důvod stažení pro {@see WithdrawProposal} */
    public const array REASON = ['reason' => self::NAME, 'facts' => []];

    public function name(): string
    {
        return self::NAME;
    }

    public function facts(Proposal $card, array $facts): array
    {
        return [self::NAME => true];
    }
}
