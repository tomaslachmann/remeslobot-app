<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Proposals\Commands\AnswersCustomerMessage;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\NotCarriedOut;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Karta schválení jako odpověď na zprávu zákazníka (#801): jediná definice, kterou {@see ApprovalType} používá pro odkaz
 * na zprávu zákazníka, nahrazení starší čekající odpovědi (#1990) i „zákazník zůstal čekat“ (#1072). Karta odpovědi je
 * karta, jejíž příkaz odpovídá na zprávu zákazníka ({@see AnswersCustomerMessage}) a na nějakou opravdu odkazuje.
 */
final readonly class AnsweredCustomerMessage
{
    public function __construct(private NotCarriedOut $notCarriedOut) {}

    /**
     * Zpráva zákazníka, na kterou uložený příkaz karty odpovídá; `null` u jiné karty nebo obsahu, který dnešní tvar nepřečte.
     *
     * @param  array{DeferredCommand, CommandCall}|null  $stored
     */
    public function inputOf(?array $stored): ?string
    {
        return $stored !== null && $stored[0] instanceof AnswersCustomerMessage ? $stored[0]->customerInputId($stored[1]->input) : null;
    }

    /**
     * Karta odpovědi (`$inputId` není `null`), která neodešla ({@see NotCarriedOut}, #1072). Kartu, kterou stáhla Bára,
     * zákazník nečeká: dostal šablonu předání nebo novou odpověď.
     */
    public function leavesWaiting(Proposal $proposal, ?string $inputId): bool
    {
        return $inputId !== null && $this->notCarriedOut->is($proposal);
    }
}
