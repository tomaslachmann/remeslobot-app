<?php

namespace App\Domain\Rooms\EmailThreads;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Co nesl příchozí e-mail vedle textu, zapsané u zprávy zákazníka (#242): vlákno (identifikátor e-mailu a starší
 * zprávy vlákna), předmět a kolik příloh poslal; po uložení příloh k tomu, jak dopadly. Zapisuje příjem e-mailu; platí
 * první zapsané, opakované doručení nic nemění. Podoba zprávy v kanálu, verze zprávy se nemění. Vlákno čte {@see EmailThread};
 * z počtu poslaných příloh a výsledku jejich uložení tah ví, co se s přílohami stalo. Ke zprávě vymazaného člověka se
 * nezapíše nic (`person_erased`): výmaz ji nechá bez obsahu a předmět by se do ní vrátil.
 */
final readonly class RecordInboundEmail implements ConcernsCustomer, ConfirmUntilGranted, PersonalInput, WithoutArea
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

    public static function personalInput(): array
    {
        return ['internetMessageId', 'references', 'subject'];
    }

    public function handle(ActionContext $context): array
    {
        $message = LockedAggregate::find(RoomMessage::class, $this->messageId);
        if ($message->author !== null) {
            UnmergedPerson::refuseErased($message->author);
        }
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
