<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\ChannelOffer;
use App\Domain\Rooms\Room;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Místnost pro hlavičku obrazovky (#183): člověk, se kterým se v ní mluví (`null` u místnosti
 * bez člověka, třeba skryté číslo), a zakázky, na které jde historii zúžit, od nejnovější. `name` je
 * celé jméno, `short_name`, `initial` a `name_forms` (pády krátkého jména) jsou data od modelu (#458):
 * `null`, dokud je nikdo nedodal, klient pak ukáže `name`; aplikace ani server je neodvozují.
 * Člověk bez jména se ukáže `identifier` (telefon, e-mail).
 * `unverified_contacts` jsou telefon nebo e-mail, které uvedl sám zákazník a nikdo je neověřil (#804): druh
 * a hodnota v zápisu pro čtení; chybí, když žádný neuvedl.
 * `contact_refused` (jen `true`, jinak chybí) je zákaz kontaktu (#1038): zákazník nechce zprávy od Báry. Řemeslník mu psát smí („Píšu sám“, „napiš mu…“),
 * aplikace ho ale před odesláním upozorní; stejný tvar je v hlavičce místnosti i na kartě návrhu.
 * `channels` jsou kanály, kterými jde zákazníkovi teď napsat („Píšu sám“, #180), `reply_channel`
 * výchozí z nich, nebo `null`. `reply_mode` je režim člověka místnosti (`silent` = „mluvím jen já“,
 * #182), `null` u místnosti bez člověka. `morning_at` je okamžik, kdy by zpráva s volbou „Ráno v …“
 * odešla (#465); chybí přes den nebo když firma okno zpráv vypnula, mobil pak volbu neukáže.
 * `sign_off` je podpis čtoucího člena („Jan Hájek, Hájek podlahy“), který „Píšu sám“ ukáže na konci textu, dokud je zpráva
 * v místnosti první: člověk nenapsal a žádná zpráva mu nedošla ani nečeká (#1591). Server ho k textu nepřidává, odejde,
 * co aplikace pošle; jinak chybí.
 * `assigned_rooms` jsou původní místnosti bez člověka přiřazené do téhle, jejichž přiřazení jde vrátit (#479); bez nich chybí.
 *
 * @property Room $resource
 */
final class RoomResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  list<Job>  $jobs
     * @param  list<Room>  $assignedRooms
     */
    public function __construct(Room $room, private readonly ?Person $person, private readonly array $jobs, private readonly ChannelOffer $offer, private readonly ?CarbonImmutable $morningAt, private readonly ?string $signOff = null, private readonly array $assignedRooms = [])
    {
        parent::__construct($room);
    }

    /** @return array{id: string, person: array{id: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null, identifier: string|null, contact_refused: bool|MissingValue, unverified_contacts: list<array{type: string, value: string}>|MissingValue}|null, jobs: AnonymousResourceCollection<int, RoomJobResource>, channels: list<string>, reply_channel: string|null, reply_mode: 'normal'|'silent'|null, morning_at: string|MissingValue, sign_off: string|MissingValue, assigned_rooms: list<array{id: string, assigned_at: string|null}>|MissingValue} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'person' => $this->person === null ? null : self::person($this->person),
            'jobs' => RoomJobResource::collection($this->jobs),
            'channels' => $this->offer->channels,
            'reply_channel' => $this->offer->replyChannel,
            'reply_mode' => $this->person?->reply_mode->value,
            /**
             * @var string
             *
             * @optional
             */
            'morning_at' => $this->morningAt?->toIso8601ZuluString('microsecond') ?? new MissingValue,
            /**
             * @var string
             *
             * @optional
             */
            'sign_off' => $this->signOff ?? new MissingValue,
            /**
             * @var list<array{id: string, assigned_at: string|null}>
             *
             * @optional
             */
            'assigned_rooms' => $this->assignedRooms === [] ? new MissingValue : array_map(self::assignedRoom(...), $this->assignedRooms),
        ];
    }

    /** @return array{id: string, assigned_at: string|null} */
    private static function assignedRoom(Room $room): array
    {
        return [
            'id' => $room->id,
            'assigned_at' => $room->assigned_at === null ? null : CarbonImmutable::parse($room->assigned_at)->toIso8601ZuluString('microsecond'),
        ];
    }

    /**
     * Člověk místnosti ve tvaru pro aplikaci, stejný v hlavičce místnosti i na kartě návrhu.
     * `identifiers` hromadně načti předem.
     *
     * @return array{id: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null, identifier: string|null, contact_refused: bool|MissingValue, unverified_contacts: list<array{type: string, value: string}>|MissingValue}
     */
    public static function person(Person $person): array
    {
        $unverified = $person->shownUnverifiedContacts();

        return [
            'id' => $person->id,
            'name' => $person->display_name,
            ...$person->nameShapes(),
            'identifier' => $person->shownIdentifier(),
            /**
             * @var bool
             *
             * @optional
             */
            'contact_refused' => $person->contact_refused === false ? new MissingValue : $person->contact_refused,
            /**
             * @var list<array{type: string, value: string}>
             *
             * @optional
             */
            'unverified_contacts' => $unverified === [] ? new MissingValue : $unverified,
        ];
    }
}
