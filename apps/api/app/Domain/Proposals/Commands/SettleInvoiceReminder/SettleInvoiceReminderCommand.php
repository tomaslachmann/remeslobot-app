<?php

namespace App\Domain\Proposals\Commands\SettleInvoiceReminder;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Actions\SettleInvoiceReminder;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\Dispatch\DispatchMessage;

/**
 * Odpověď na kartě o platbě vyřídí připomínku, která na ni čekala (#1522): {@see SettleInvoiceReminder} za řemeslníka,
 * který odpověděl. Vstup je faktura z karty po „Nezaplatil, připomeň“ (pustí se schválená připomínka; není-li, Bára
 * připraví další), nebo `null` po každé jiné odpovědi (co čeká ve frontě, neodejde). Místnost zákazníka je subjekt
 * karty. Podpis zařízení se nežádá: zprávu už jednou schválil.
 */
final readonly class SettleInvoiceReminderCommand implements DeferredCommand
{
    public const string NAME = 'settle_invoice_reminder';

    /** Klíč výsledku: pustila se připomínka, kterou už dřív schválil? */
    public const string RELEASED = SettleInvoiceReminder::RELEASED;

    public function __construct(private Actions $actions) {}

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

        // Nový pokus odejde po konci okna na vrácení jako první zařazení, ne až s další minutou plánovače.
        return isset($result->data['dispatch_after']) ? DispatchMessage::afterQueued($command->companyId, $result) : $result;
    }
}
