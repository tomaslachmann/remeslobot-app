<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Person;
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

        $author = $this->person($this->authorPersonId);
        $identity = new InboundIdentity(
            $channel,
            $this->authorKind,
            $author,
            $this->roomPersonId === null ? $author : $this->person($this->roomPersonId),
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
     * ID člověka této firmy, nebo `null`, když žádné nepřišlo. ID, které ve firmě není
     * (cizí firma, není UUID), je 404, ne chyba cizího klíče.
     *
     * TODO(#1113): ID sloučeného člověka mimo `ResolveSender` (relace výlohy přes `senderPersonId`, odkaz do portálu)
     * vede přes sloučení: autor i místnost výsledného, ne nová místnost a autor sloučeného (#1112, review S4).
     */
    private function person(?string $personId): ?string
    {
        return $personId === null ? null : AggregateLookup::find(Person::class, $personId)->id;
    }
}
