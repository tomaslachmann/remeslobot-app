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
 * Uloží u příchozí zprávy, co z ní vzala karanténa (#1758). Volá ji {@see Inbox::screen()} po karanténě v jobu
 * a dodatečně před tahem s modelem. Zapíše jen zprávu, která je pořád ve stavu `$expected`, pod zámkem jejího řádku:
 * opakovaný job, souběžné volání ani pozdní úklid výsledek nepřepíše (`settled = false`).
 *
 * - Ze stavu {@see Extraction::PENDING} (job karantény, úklid jobu, dočištění) zapíše výsledek i stav
 *   {@see Extraction::SKIPPED} (úsporný režim) a událost `room.message_screened`, na kterou začne tah.
 * - Ze stavu {@see Extraction::SKIPPED} (dodatečné čtení, část B) zapíše jen výsledek karantény, bez události: na zprávu
 *   už tah odpověděl, čte ji teprve další tah s modelem.
 */
final readonly class SettleQuarantine implements Action, Free
{
    /**
     * @param  array<string, mixed>  $quarantine  {@see Extraction::toArray()} nebo {@see Extraction::SKIPPED}
     * @param  array<string, mixed>  $expected  {@see Extraction::PENDING} nebo {@see Extraction::SKIPPED}
     */
    public function __construct(
        public string $messageId,
        public array $quarantine,
        public array $expected = Extraction::PENDING,
    ) {}

    public function handle(ActionContext $context): array
    {
        $late = Extraction::skipped($this->expected);
        if (! $late && ! Extraction::awaits($this->expected)) {
            throw new InvalidArgumentException('Karanténa se zapisuje jen u čekající nebo vynechané zprávy.');
        }
        $skip = ! $late && Extraction::skipped($this->quarantine);
        if (! $skip && Extraction::fromStored($this->quarantine)?->toArray() !== $this->quarantine) {
            throw new InvalidArgumentException('Výsledek karantény nemá uložený tvar.');
        }
        $message = Str::isUuid($this->messageId)
            ? RoomMessage::query()->whereKey($this->messageId)->where('direction', MessageDirection::Inbound)->lockForUpdate()->first()
            : null;
        if ($message === null) {
            throw (new ModelNotFoundException)->setModel(RoomMessage::class, [$this->messageId]);
        }
        if (($message->quarantine['status'] ?? null) !== $this->expected['status']) {
            return ['message_id' => $message->id, 'settled' => false];
        }

        $message->quarantine = $this->quarantine;
        $message->save();
        if (! $late) {
            $context->record(MessageScreened::class, $message->id, ['room_id' => $message->room_id, 'channel' => $message->channel]);
        }

        return ['message_id' => $message->id, 'settled' => true];
    }
}
