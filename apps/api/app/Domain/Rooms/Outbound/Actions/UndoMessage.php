<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\StatusChange;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Řemeslník ťukne „Vrátit“ (nebo o to požádá parťáka, který jedná za něj): zpráva, která ještě čeká ve frontě (okno na vrácení, tiché hodiny),
 * se neodešle a zůstane v místnosti ve stavu `undone` (ADR 0038). Jakmile ji dispečer vzal
 * k odeslání, vrátit nejde (`already_dispatched`); zámek zprávy oba kroky řadí za sebou.
 * Vrácená zpráva vrátit jde znovu beze změny, stažená nebo neodeslaná ne (`not_queued`).
 *
 * Nový pokus zprávy, o které se neví, jestli došla (`retries_unknown`), „Vrátit“ zruší jen sám:
 * zpráva se vrátí do `unknown`, zůstane v historii jako možná doručená a dál se počítá do stropu
 * (rozhodnutí zakladatele 14. 11. 2026, #752). Dohledání u poskytovatele se neobnoví, nový pokus
 * nikam neodešel a na předchozí řemeslník už odpověděl.
 */
final readonly class UndoMessage implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever
{
    public function __construct(public string $messageId) {}

    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        if (! $context->actor->actsForUser()) {
            throw new Rejection('tradesman_only', 'Zprávu vrací řemeslník.');
        }
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);

        // Druhé ťuknutí na už vrácenou zprávu je úspěch beze změny.
        if ($message->status === OutboundStatus::Undone) {
            return ['message_id' => $message->id, 'status' => OutboundStatus::Undone->value];
        }
        if ($message->status === null || in_array($message->status, OutboundStatus::dropped(), true)) {
            throw new Rejection('not_queued', 'Zpráva nečeká na odeslání a neodejde, není co vracet.', ['status' => $message->status?->value]);
        }
        if ($message->status !== OutboundStatus::Queued) {
            throw new Rejection('already_dispatched', 'Zpráva už odešla nebo se odesílá, vrátit ji nejde.', ['status' => $message->status->value]);
        }
        // TODO(#1055): mobil po „Vrátit“ s odpovědí `unknown` zatím počítá jen s `undone` (schová zprávu, vrátí text do psaní).
        if ($message->retries_unknown) {
            StatusChange::apply($context, $message, OutboundStatus::Unknown, ['retries_unknown' => false, 'lookups' => Dispatcher::LOOKUPS]);

            return ['message_id' => $message->id, 'status' => OutboundStatus::Unknown->value];
        }
        StatusChange::apply($context, $message, OutboundStatus::Undone);

        return ['message_id' => $message->id, 'status' => OutboundStatus::Undone->value];
    }
}
