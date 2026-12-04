<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\Events\MessageScreened;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Uloží u příchozí zprávy, co z ní vzala karanténa (#1758), a zapíše `room.message_screened`, na kterou začne tah.
 * Volá ji {@see Inbox::screen()} po karanténě v jobu. Zapíše jen zprávu, která na karanténu pořád čeká
 * ({@see Extraction::PENDING}), pod zámkem jejího řádku: opakovaný job ani souběžné volání výsledek nepřepíše a událost
 * nezdvojí (`settled = false`).
 */
final readonly class SettleQuarantine implements Action, Free
{
    /**
     * @param  array<string, mixed>  $quarantine  {@see Extraction::toArray()}
     */
    public function __construct(
        public string $messageId,
        public array $quarantine,
    ) {}

    public function handle(ActionContext $context): array
    {
        if (Extraction::awaits($this->quarantine) || Extraction::fromStored($this->quarantine)?->toArray() !== $this->quarantine) {
            throw new InvalidArgumentException('Výsledek karantény nemá uložený tvar.');
        }
        $message = Str::isUuid($this->messageId)
            ? RoomMessage::query()->whereKey($this->messageId)->where('direction', MessageDirection::Inbound)->lockForUpdate()->first()
            : null;
        if ($message === null) {
            throw (new ModelNotFoundException)->setModel(RoomMessage::class, [$this->messageId]);
        }
        if (! Extraction::awaits($message->quarantine)) {
            return ['message_id' => $message->id, 'settled' => false];
        }

        $message->quarantine = $this->quarantine;
        $message->save();
        $context->record(MessageScreened::class, $message->id, ['room_id' => $message->room_id, 'channel' => $message->channel]);

        return ['message_id' => $message->id, 'settled' => true];
    }
}
