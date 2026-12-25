<?php

namespace App\Domain\Proposals;

use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\SettleInvoiceReminder\InvoiceReminderDrafts;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;

/**
 * Čeká už u řemeslníka karta s připomínkou téže faktury (#1522, #53)? Druhá pak nevznikne, ať o připomínku řekne tlačítkem,
 * nebo větou. Počítá se i karta ve sloučené místnosti, ale jen dokud její text z aktuální faktury pořád platí: kartu se
 * starou částkou stáhne změna faktury.
 */
final readonly class WaitingInvoiceReminder
{
    public function __construct(private InvoiceReminderDrafts $drafts) {}

    /** Čekající karta s připomínkou faktury `$documentId` v místnosti `$roomId`, nebo `null`. */
    public function card(string $companyId, string $roomId, string $documentId): ?Proposal
    {
        return CompanyContext::run($companyId, fn (): ?Proposal => RoomSubject::openIn($roomId)->where('type', ApprovalType::NAME)
            ->where('payload->command->type', CustomerReplyCommand::NAME)->where('payload->command->input->reply->ids->invoice', strtolower($documentId))
            ->get()->first(fn (Proposal $card): bool => $this->drafts->current($card)));
    }
}
