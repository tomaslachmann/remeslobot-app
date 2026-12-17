<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\Outdated;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Withdrawals\WithdrawalReason;

/**
 * Čekající karta s připomínkou platby faktury (#53) se stáhla, protože se faktura změnila: řemeslník zapsal platbu
 * nebo ji vzal zpět, nebo k ní vyšel dobropis ({@see WithdrawOutdatedReminderCards}). Fakt výsledku `invoice_changed`
 * řekne Báře číslo faktury a co na ní teď zbývá (`outstanding` ve tvaru k vyslovení), nebo `settled`, když už nezbývá
 * nic. Kód větu za řemeslníka nepíše (ADR 0049 zásada 5); o kartě Bára nemluví, jen o tom, co platí.
 */
final readonly class InvoiceChangedWithdrawal implements WithdrawalReason
{
    public const string NAME = 'invoice_changed';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Důvod stažení karty připomínky faktury `$number`; `$outstanding` je zbytek k vyslovení, `null` = nic nezbývá.
     *
     * @return array{reason: string, facts: array<string, mixed>}
     */
    public static function of(?string $number, ?string $outstanding): array
    {
        return ['reason' => self::NAME, 'facts' => ['invoice' => $number, ...($outstanding === null ? ['settled' => true] : ['outstanding' => $outstanding])]];
    }

    public function facts(Proposal $card, array $facts): array
    {
        return [self::NAME => $facts];
    }
}
