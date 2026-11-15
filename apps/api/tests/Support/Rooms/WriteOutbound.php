<?php

namespace Tests\Support\Rooms;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\RoomMessage;

/**
 * Odchozí zpráva parťáka do místnosti, jak ji v testu zapíše {@see RecordingOutbound}; s kódem
 * `$rejectWith` ji odchozí zprávy odmítnou (strop, pevná hranice #36). `$createdAt` zkouší
 * zadaný čas (import s časem poskytovatele), který trigger databáze přepíše. `$idempotencyKey` a `$template` zpráva nese
 * jako v provozu (`QueueMessage`): podle klíče odchozí zprávy poznají, že zákazník odpověď má, podle šablony
 * odliší šablonu od odpovědi (zrušení přiřazení).
 */
final readonly class WriteOutbound implements Action, Free
{
    public function __construct(
        public string $roomId,
        public string $channel,
        public string $body,
        public string $initiatedBy,
        public ?string $rejectWith = null,
        public ?string $createdAt = null,
        public ?string $idempotencyKey = null,
        public ?string $template = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        if ($this->rejectWith !== null) {
            throw new Rejection($this->rejectWith, 'Odchozí zprávy zprávu odmítly.');
        }
        $message = RoomMessage::query()->create([
            'room_id' => $this->roomId,
            'direction' => MessageDirection::Outbound,
            'author_kind' => AuthorKind::Assistant,
            'channel' => $this->channel,
            'body' => $this->body,
            'status' => OutboundStatus::Sent,
            'initiated_by' => $this->initiatedBy,
            'dispatch_after' => now(),
            'send_window' => CompanyWindow::NAME,
            'local_date' => now()->format('Y-m-d'),
            'idempotency_key' => $this->idempotencyKey,
            'template' => $this->template,
            ...($this->createdAt === null ? [] : ['created_at' => $this->createdAt]),
        ]);

        return ['message_id' => $message->id, 'created_at' => $message->created_at?->format('Y-m-d H:i:s.uP')];
    }
}
