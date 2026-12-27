<?php

namespace App\Domain\Proposals\Commands\SettleInvoiceReminder;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\SettleInvoiceReminder;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\Contents\Template\TemplateReply;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\ResendMessage\Returned\ReturnedMessageQuestion;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;

/**
 * Odpověď na kartě o platbě vyřídí připomínku, která na ni čekala (#1522): {@see SettleInvoiceReminder} za řemeslníka,
 * který odpověděl. Vstup je faktura z karty po „Nezaplatil, připomeň“ (pustí se schválená připomínka; není-li,
 * vznikne hned karta s připomínkou ke schválení, {@see self::card()}), nebo `null` po každé jiné odpovědi (co čeká ve
 * frontě, neodejde). Místnost zákazníka je subjekt karty. Podpis zařízení se nežádá: pustí se jen zpráva, kterou už
 * jednou schválil, a novou teprve schválí. Čeká-li na puštěnou připomínku otázka po stornu platby, stáhne se: odpověděl na
 * ni právě tímhle ({@see ReturnedMessageQuestion::withdraw()}, #2479).
 */
final readonly class SettleInvoiceReminderCommand implements DeferredCommand
{
    public const string NAME = 'settle_invoice_reminder';

    /** Klíč výsledku: pustila se připomínka, kterou už dřív schválil? */
    public const string RELEASED = SettleInvoiceReminder::RELEASED;

    /** Klíč výsledku: kolik připomínek, které čekaly na odeslání, se stáhlo. */
    public const string STOPPED = SettleInvoiceReminder::STOPPED;

    public function __construct(private Actions $actions, private ReturnedMessageQuestion $returned) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['document_id'], [], 'invalid_payload');
        PayloadFields::id($input, 'document_id', 'invalid_payload', nullable: true);
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Připomínku platby jde vyřídit jen u karty zákazníka.');
        }
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{document_id: string|null} $input */
        $input = $command->input;
        $result = $this->actions->run($actor, new SettleInvoiceReminder($command->subject->id, $command->proposalId, $input['document_id']), $command->idempotencyKey);

        if ($result->ok() && is_string($result->data['message_id'] ?? null)) {
            $this->returned->withdraw(Actor::assistantFor($command->companyId, $command->approvedBy), $result->data['message_id'], $command->idempotencyKey);
        }
        if ($input['document_id'] !== null && $result->ok() && ($result->data[self::RELEASED] ?? false) !== true) {
            try {
                $this->card($command, $input['document_id']);
            } catch (Rejection $rejection) {
                // Stažení staré připomínky platí; odpověď skončí neprovedená a důvod se řemeslník dozví v rozhovoru.
                return Result::rejected($rejection);
            }
        }

        // Nový pokus odejde po konci okna na vrácení jako první zařazení, ne až s další minutou plánovače.
        return isset($result->data['dispatch_after']) ? DispatchMessage::afterQueued($command->companyId, $result) : $result;
    }

    /**
     * Karta s připomínkou faktury `$documentId` ke schválení (zakladatel 23. 12. 2026: „Připravit další připomínku na
     * kartu“). Připraví ji kód, ne myšlení: faktura, šablona i částka jsou dané a o odeslání rozhodne řemeslník na kartě.
     * Karta s připomínkou téže faktury, která už čeká (i ve sloučené místnosti) a jejíž text pořád platí, stačí, stejně jako
     * čekající otázka po stornu platby, jestli zastavenou připomínku poslat (#2479); kartu se
     * starou částkou stáhne změna faktury, takže vznikne nová.
     *
     * @throws Rejection když připomínka vzniknout nemůže
     */
    private function card(ApprovedCommand $command, string $documentId): void
    {
        $drafts = app(InvoiceReminderDrafts::class);
        if ($drafts->waiting($command->companyId, $documentId) !== null) {
            return;
        }
        $draft = $drafts->draft($command->companyId, $command->subject->id, $documentId);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém je i tenhle.
        $raised = app(Proposals::class)->raise(Actor::assistantFor($command->companyId, $command->approvedBy), new RaiseProposal(
            ApprovalType::NAME,
            $command->subject->type,
            $command->subject->id,
            ApprovalPayload::of($draft['question'], TemplateReply::command($draft['text'], $draft['template'], $draft['ids'])),
            "{$command->idempotencyKey}:reminder",
            followsId: $command->proposalId,
        ));
        if (! $raised->ok()) {
            throw new Rejection($raised->rejectionCode('rejected'), (string) $raised->reason);
        }
    }
}
