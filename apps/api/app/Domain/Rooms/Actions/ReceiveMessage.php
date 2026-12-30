<?php

namespace App\Domain\Rooms\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\InboundRouting\InboundRoute;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\Internal\InboundChecks;
use App\Domain\Rooms\Internal\InboundIdentity;
use App\Domain\Rooms\Internal\RoomRecords;
use App\Domain\Rooms\JobChoice\JobChoice;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\MessageRejected;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Database\TransactionLock;
use Illuminate\Support\Str;

/**
 * Uloží příchozí zprávu do místnosti (agregát zpráva, ADR 0038). Odesílatele už určil
 * dřívější samostatný příkaz (`ResolveSender`); volá ji {@see Inbox}, ne adaptér kanálu.
 *
 * - Tatáž zpráva od poskytovatele (`provider`, `provider_message_id`) se uloží jednou:
 *   opakování vrátí uloženou zprávu s `duplicate = true` a nic nezapíše. Jiná zpráva se
 *   stejným ID (jiný odesílatel, místnost nebo obsah) je odmítnutí `provider_message_conflict`.
 * - Místnost patří `roomPersonId` (zákazník, za kterého píše kontaktní osoba), jinak
 *   autorovi. Člověk má jednu místnost; chybí-li, vznikne.
 * - `routed` (odesílatel poznaný podle čísla nebo adresy): bez `roomPersonId` se zeptá modulů {@see InboundRoute}, jestli
 *   autor nepíše za někoho jiného (#137). Čte se v transakci zápisu, autor zůstává ten, kdo psal.
 *   Výjimky pro každý modul drží {@see self::mayRoute()}. Když by zpráva mohla patřit k zakázkám víc zákazníků, zůstane
 *   u autora a čeká, až zakázku vybere řemeslník ({@see self::awaitsJobChoice()}).
 * - Bez autora i bez místnosti (skryté nebo neplatné číslo) jde zpráva do místnosti bez
 *   člověka: podle `conversationKey` do místnosti téhož rozhovoru, bez něj do vlastní.
 * - `quarantine` je, co ze zprávy kanálu s karanténou vzala karanténa (`Extraction::toArray()`);
 *   opakované doručení ho nemění.
 * - `senderIdentifierId` je identifikátor autora, ze kterého zpráva přišla (číslo SMS, volající); na něj jde odpověď SMS
 *   (#1037). Doplní ho {@see Inbox} u kanálu, který odesílatele pozná identifikátorem.
 * - Autor a člověk místnosti sloučený do jiného (#1112) vedou na výsledného, i s ID od adaptéru (relace výlohy)
 *   nebo z `ResolveSender` před sloučením: zpráva zákazníka se neodmítne a neztratí (rozhodnutí koordinátora
 *   21. 11. 2026, #1113). Lidé se zamknou `FOR SHARE` před místností, ve stejném pořadí jako sloučení.
 * - Vymazanému člověku (#1569) se zpráva neuloží (`person_erased`); odesílatele poznaného podle adresy pozná {@see Inbox}
 *   znovu a zpráva skončí u nového člověka.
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
        public ?string $senderIdentifierId = null,
        public bool $routed = false,
    ) {}

    /**
     * @throws MessageRejected
     * @throws Rejection
     */
    public function handle(ActionContext $context): array
    {
        $channel = InboundChecks::channel($this->channel)->name();
        InboundChecks::providerMessageId($this->provider, $this->providerMessageId);
        InboundChecks::authorKind($this->authorKind);

        // Souběžné doručení téže zprávy jde za sebou, druhé najde první a nic nezapíše.
        TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:{$this->provider}:{$this->providerMessageId}");

        $routedPersonId = $this->roomPersonId === null ? $this->routedRoomPersonId() : null;
        [$writer, $owner] = self::current($this->authorPersonId, $this->roomPersonId ?? $routedPersonId);
        // Vymazaný autor nebo zákazník určený adaptérem (#1569); směrování k vymazanému odmítne `mayRoute()`.
        foreach (array_filter([$writer, $routedPersonId === null ? $owner : null]) as $person) {
            UnmergedPerson::refuseErased($person);
        }
        $author = $writer?->id;
        $roomPerson = $routedPersonId !== null && ! self::mayRoute($writer, $owner) ? null : $owner?->id;
        $identity = new InboundIdentity(
            $channel,
            $this->authorKind,
            $author,
            $roomPerson ?? $author,
            $this->conversationKey,
            $this->body,
            $this->routed,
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
            'sender_identifier_id' => $this->senderIdentifier($author),
            ...($this->awaitsJobChoice($writer) ? ['awaits_job_choice' => true, 'excluded_from_turn' => true] : []),
        ]);
        $context->record(MessageReceived::class, $message->id, ['room_id' => $room->id, 'channel' => $channel]);

        return ['message_id' => $message->id, 'room_id' => $room->id, 'author_person_id' => $author, 'duplicate' => false];
    }

    /** Čí je místnost podle směrování ({@see InboundRoutes}); `null` u nesměrované zprávy a bez autora. */
    private function routedRoomPersonId(): ?string
    {
        return $this->routed && $this->authorPersonId !== null
            ? app(InboundRoutes::class)->roomPersonId(PersonMerge::currentId($this->authorPersonId))
            : null;
    }

    /**
     * Neví se, které zakázky více zákazníků se zpráva týká ({@see InboundRoutes::jobsToAsk()})? Pak čeká v místnosti
     * odesílatele na odpověď řemeslníka ({@see JobChoice}) a vstupem tahu do té doby není. V režimu „mluvím jen já“ se Bára
     * neptá: zpráva patří do jeho místnosti tak jako tak.
     */
    private function awaitsJobChoice(?Person $author): bool
    {
        return $this->routed && $this->roomPersonId === null && $author !== null && ! RoomCustomer::silentPerson($author)
            && app(InboundRoutes::class)->jobsToAsk($author->id) !== [];
    }

    /**
     * Smí zpráva odesílatele `$author` do místnosti `$owner`? Rozhoduje se až pod zámkem lidí, pro každý modul směrování
     * stejně: odesílatel v režimu „mluvím jen já“ zůstane ve své místnosti, kde režim platí ({@see RoomCustomer::silent()}
     * čte člověka místnosti), a k člověku s vymazanými údaji (#296) se nic nového nezapisuje.
     */
    private static function mayRoute(?Person $author, ?Person $owner): bool
    {
        return $author !== null && ! RoomCustomer::silentPerson($author) && $owner?->erased_at === null;
    }

    /**
     * Identifikátor, ze kterého zpráva přišla, jen když patří autorovi (#1037). Identifikátor se při sloučení přesouvá
     * s člověkem pod jeho zámkem, autor je výsledný člověk zamčený `FOR SHARE`, takže se shodují; jinak se neuloží nic
     * a odpověď vezme číslo člověka. Identifikátor, který ve firmě není (mezi párováním odesílatele a zápisem ho
     * řemeslník odebral, `RemovePersonIdentifier`, nebo patří cizí firmě), se neuloží stejně jako cizí; ID, které
     * není UUID, je 404.
     */
    private function senderIdentifier(?string $author): ?string
    {
        if ($this->senderIdentifierId === null) {
            return null;
        }
        $identifier = Str::isUuid($this->senderIdentifierId)
            ? PersonIdentifier::query()->find($this->senderIdentifierId)
            : AggregateLookup::find(PersonIdentifier::class, $this->senderIdentifierId);

        return $author !== null && $identifier?->person_id === $author ? $identifier->id : null;
    }

    /**
     * Výslední lidé k ID ze vstupu (`null` zůstane), zamčení `FOR SHARE` před místností v pořadí podle ID jako ve
     * sloučení ({@see UnmergedPerson::shareCurrentMany()}), takže se příjem se sloučením kontaktní osoby a zákazníka
     * nezamkne navzájem. ID, které ve firmě není (cizí firma, není UUID), je 404, ne chyba cizího klíče.
     *
     * @return array{0: Person|null, 1: Person|null}
     */
    private static function current(?string $authorPersonId, ?string $roomPersonId): array
    {
        $ids = [$authorPersonId, $roomPersonId];
        $current = UnmergedPerson::shareCurrentMany(array_values(array_filter($ids, is_string(...))));

        return array_map(fn (?string $id) => $id === null ? null : $current[strtolower($id)], $ids);
    }
}
