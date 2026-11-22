<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\InboundIdentity;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\MessageRejected;
use App\Support\Database\TransactionLock;

/**
 * Uloží příchozí zprávu do místnosti (agregát zpráva, ADR 0038). Odesílatele už určil
 * dřívější samostatný příkaz (`ResolveSender`); volá ji {@see Inbox}, ne adaptér kanálu.
 *
 * - Tatáž zpráva od poskytovatele (`provider`, `provider_message_id`) se uloží jednou:
 *   opakování vrátí uloženou zprávu s `duplicate = true` a nic nezapíše. Jiná zpráva se
 *   stejným ID (jiný odesílatel, místnost nebo obsah) je odmítnutí `provider_message_conflict`.
 * - Místnost patří `roomPersonId` (zákazník, za kterého píše kontaktní osoba), jinak
 *   autorovi. Člověk má jednu místnost; chybí-li, vznikne.
 * - Bez autora i bez místnosti (skryté nebo neplatné číslo) jde zpráva do místnosti bez
 *   člověka: podle `conversationKey` do místnosti téhož rozhovoru, bez něj do vlastní.
 * - `quarantine` je, co ze zprávy kanálu s karanténou vzala karanténa (`Extraction::toArray()`);
 *   opakované doručení ho nemění.
 * - Autor a člověk místnosti sloučený do jiného (#1112) vedou na výsledného, i s ID od adaptéru (relace výlohy)
 *   nebo z `ResolveSender` před sloučením: zpráva zákazníka se neodmítne a neztratí (rozhodnutí koordinátora
 *   21. 11. 2026, #1113). Lidé se zamknou `FOR SHARE` před místností, ve stejném pořadí jako sloučení.
 */
final readonly class ReceiveMessage implements Action, Free
{
    private const string LOCK_SCOPE = 'inbound_message';

    /**
     * @param  array<string, mixed>|null  $quarantine
     */
    public function __construct(
        public string $channel,
        public string $provider,
        public string $providerMessageId,
        public string $body,
        public ?string $authorPersonId = null,
        public ?string $roomPersonId = null,
        public ?string $conversationKey = null,
        public AuthorKind $authorKind = AuthorKind::Customer,
        public ?array $quarantine = null,
    ) {}

    /**
     * @throws MessageRejected
     */
    public function handle(ActionContext $context): array
    {
        $channel = InboundChecks::channel($this->channel)->name();
        InboundChecks::providerMessageId($this->provider, $this->providerMessageId);
        InboundChecks::authorKind($this->authorKind);

        // Souběžné doručení téže zprávy jde za sebou, druhé najde první a nic nezapíše.
        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:{$this->provider}:{$this->providerMessageId}");

        [$author, $roomPerson] = self::current($this->authorPersonId, $this->roomPersonId);
        $identity = new InboundIdentity(
            $channel,
            $this->authorKind,
            $author,
            $this->roomPersonId === null ? $author : $roomPerson,
            $this->conversationKey,
            $this->body,
        );

        if (($stored = InboundChecks::stored($this->provider, $this->providerMessageId, $identity)) !== null) {
            return ['message_id' => $stored->id, 'room_id' => $stored->room_id, 'author_person_id' => $stored->author_person_id, 'duplicate' => true];
        }

        $room = $identity->roomPersonId === null
            ? RoomRecords::withoutPerson($context, $channel, $this->conversationKey)
            : RoomRecords::forPerson($context, $identity->roomPersonId);

        $origin = $room->assigned_room_id === null ? null : $room->id;
        $room = RoomRecords::lockCurrent($context, $room);

        $message = $room->messages()->create([
            'origin_room_id' => $origin,
            'direction' => MessageDirection::Inbound,
            'author_kind' => $this->authorKind,
            'author_person_id' => $author,
            'channel' => $channel,
            'body' => $this->body,
            'provider' => $this->provider,
            'provider_message_id' => $this->providerMessageId,
            'quarantine' => $this->quarantine,
        ]);
        $context->record(MessageReceived::class, $message->id, ['room_id' => $room->id, 'channel' => $channel]);

        return ['message_id' => $message->id, 'room_id' => $room->id, 'author_person_id' => $author, 'duplicate' => false];
    }

    /**
     * Výslední lidé k ID ze vstupu (`null` zůstane), zamčení `FOR SHARE` před místností
     * ({@see UnmergedPerson::shareCurrent()}). Lidé se zamykají v pořadí podle ID jako ve sloučení, takže se příjem
     * se sloučením kontaktní osoby a zákazníka nezamkne navzájem. ID, které ve firmě není (cizí firma, není UUID),
     * je 404, ne chyba cizího klíče.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function current(?string $authorPersonId, ?string $roomPersonId): array
    {
        $ids = array_map(fn (?string $id) => $id === null ? null : strtolower($id), [$authorPersonId, $roomPersonId]);
        $ordered = array_values(array_unique(array_filter($ids, is_string(...))));
        sort($ordered, SORT_STRING);
        $current = [];
        foreach ($ordered as $id) {
            $current[$id] = UnmergedPerson::shareCurrent($id)->id;
        }

        return [$ids[0] === null ? null : $current[$ids[0]], $ids[1] === null ? null : $current[$ids[1]]];
    }
}
