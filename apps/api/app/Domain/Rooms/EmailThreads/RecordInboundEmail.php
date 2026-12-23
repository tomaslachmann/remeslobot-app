<?php

namespace App\Domain\Rooms\EmailThreads;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Co nesl příchozí e-mail vedle textu, zapsané u zprávy zákazníka (#242): vlákno (identifikátor e-mailu a starší
 * zprávy vlákna), předmět a kolik příloh poslal; po uložení příloh k tomu, jak dopadly. Zapisuje příjem e-mailu; platí
 * první zapsané, opakované doručení nic nemění. Podoba zprávy v kanálu, verze zprávy se nemění. Vlákno čte {@see EmailThread};
 * z počtu poslaných příloh a výsledku jejich uložení tah ví, co se s přílohami stalo.
 */
final readonly class RecordInboundEmail implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** Délka sloupce `room_messages.subject`. */
    private const int MAX_SUBJECT = 200;

    /**
     * @param  string|null  $internetMessageId  hlavička `Message-ID` ve tvaru `<…>`; `null`, když ji e-mail nemá
     * @param  string  $references  identifikátory starších zpráv vlákna oddělené mezerou
     * @param  string  $subject  předmět, jak ho napsal zákazník; prázdný se neuloží
     * @param  int  $attachments  kolik příloh e-mail nesl
     * @param  array{same_content: int, rejected: list<string>}|null  $outcome  jak dopadlo uložení příloh; `null`, dokud neskončilo
     */
    public function __construct(public string $messageId, public ?string $internetMessageId, public string $references, public string $subject, public int $attachments, public ?array $outcome = null) {}

    /** Zákazník místnosti zprávy: pod stropem neprojde krok nad zprávou jiného zákazníka. */
    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        if ($message->email_attachments === null) {
            $subject = trim($this->subject);
            $message->fill([
                'email_message_id' => $this->internetMessageId,
                'email_references' => $this->internetMessageId === null || $this->references === '' ? null : $this->references,
                'email_attachments' => max(0, $this->attachments),
                'subject' => $subject === '' ? null : mb_substr($subject, 0, self::MAX_SUBJECT),
            ]);
        }
        if ($this->outcome !== null && $message->email_attachment_outcome === null) {
            $message->email_attachment_outcome = $this->outcome;
        }
        $message->save();

        return ['recorded' => true];
    }
}
