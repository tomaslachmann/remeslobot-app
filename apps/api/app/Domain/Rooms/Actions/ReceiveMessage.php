<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Database\TransactionLock;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use InvalidArgumentException;

/**
 * Uloží příchozí zprávu do místnosti (agregát zpráva, ADR 0038). Odesílatele už určil
 * dřívější samostatný příkaz (`ResolveSender`); volá ji {@see Inbox}, ne adaptér kanálu.
 *
 * - Tatáž zpráva od poskytovatele (`provider`, `provider_message_id`) se uloží jednou:
 *   opakování vrátí uloženou zprávu s `duplicate = true` a nic nezapíše.
 * - Místnost patří `roomPersonId` (zákazník, za kterého píše kontaktní osoba), jinak
 *   autorovi. Člověk má jednu místnost; chybí-li, vznikne.
 * - Bez autora i bez místnosti (skryté nebo neplatné číslo) dostane zpráva vlastní místnost
 *   bez člověka, aby se neztratila a nemíchala se se zprávami jiných neznámých lidí.
 */
final readonly class ReceiveMessage implements Action
{
    private const string LOCK_SCOPE = 'inbound_message';

    public function __construct(
        public string $channel,
        public string $provider,
        public string $providerMessageId,
        public string $body,
        public ?string $authorPersonId = null,
        public ?string $roomPersonId = null,
    ) {}

    public function handle(ActionContext $context): array
    {
        $channel = app(Channels::class)->get($this->channel)->name();

        if (trim($this->provider) === '' || trim($this->providerMessageId) === '') {
            throw new InvalidArgumentException('Příchozí zpráva potřebuje poskytovatele a jeho ID zprávy.');
        }

        // Souběžné doručení téže zprávy jde za sebou, druhé najde první a nic nezapíše.
        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:{$this->provider}:{$this->providerMessageId}");

        $stored = RoomMessage::query()
            ->where('provider', $this->provider)
            ->where('provider_message_id', $this->providerMessageId)
            ->first(['id', 'room_id', 'author_person_id']);

        if ($stored !== null) {
            return ['message_id' => $stored->id, 'room_id' => $stored->room_id, 'author_person_id' => $stored->author_person_id, 'duplicate' => true];
        }

        $author = $this->existing($this->authorPersonId);
        $owner = $this->roomPersonId === null ? $author : $this->existing($this->roomPersonId);
        $room = $owner === null
            ? Room::query()->create(['person_id' => null])
            : Room::query()->firstOrCreate(['person_id' => $owner]);

        $message = $room->messages()->create([
            'direction' => MessageDirection::Inbound,
            'author_kind' => AuthorKind::Customer,
            'author_person_id' => $author,
            'channel' => $channel,
            'body' => $this->body,
            'provider' => $this->provider,
            'provider_message_id' => $this->providerMessageId,
        ]);
        $context->record(MessageReceived::class, $message->id, ['room_id' => $room->id, 'channel' => $channel]);

        return ['message_id' => $message->id, 'room_id' => $room->id, 'author_person_id' => $author, 'duplicate' => false];
    }

    /**
     * ID člověka této firmy, nebo `null`, když žádné nepřišlo. ID, které ve firmě není
     * (cizí firma, není UUID), je 404, ne chyba cizího klíče.
     */
    private function existing(?string $personId): ?string
    {
        if ($personId !== null && ! app(PersonLookup::class)->exists($personId)) {
            throw (new ModelNotFoundException)->setModel(Person::class, [$personId]);
        }

        return $personId;
    }
}
