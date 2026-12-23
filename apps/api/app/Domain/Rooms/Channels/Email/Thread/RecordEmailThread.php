<?php

namespace App\Domain\Rooms\Channels\Email\Thread;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Rooms\Channels\Email\EmailSubject;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Vlákno příchozího e-mailu u zprávy zákazníka (#242): identifikátor e-mailu, starší zprávy vlákna a jeho předmět.
 * Zapisuje příjem e-mailu hned po uložení zprávy; platí první zapsané, opakované doručení nic nemění. Podoba zprávy
 * v kanálu, verze zprávy se nemění. Čte ho {@see EmailThread}.
 */
final readonly class RecordEmailThread implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /**
     * @param  string  $internetMessageId  hlavička `Message-ID` ve tvaru `<…>`
     * @param  string  $references  identifikátory starších zpráv vlákna oddělené mezerou
     * @param  string  $subject  předmět, jak ho napsal zákazník; prázdný se neuloží
     */
    public function __construct(public string $messageId, public string $internetMessageId, public string $references, public string $subject) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        if ($message->email_message_id === null) {
            $message->fill([
                'email_message_id' => $this->internetMessageId,
                'email_references' => $this->references === '' ? null : $this->references,
                'subject' => trim($this->subject) === '' ? null : EmailSubject::line($this->subject),
            ])->save();
        }

        return ['email_message_id' => $message->email_message_id];
    }
}
