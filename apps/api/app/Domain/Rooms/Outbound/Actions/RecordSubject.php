<?php

namespace App\Domain\Rooms\Outbound\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Předmět, se kterým odchozí zpráva odchází e-mailem (#2006), zapisuje dispečer při prvním odeslání. Platí první zapsaný:
 * další pokus i souběžné odeslání dostanou uložený předmět, ne nový. Podoba zprávy v kanálu, verze zprávy se nemění.
 */
final readonly class RecordSubject implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    public function __construct(public string $messageId, public string $subject) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        if ($message->subject === null) {
            $message->fill(['subject' => $this->subject])->save();
        }

        return ['subject' => $message->subject];
    }
}
