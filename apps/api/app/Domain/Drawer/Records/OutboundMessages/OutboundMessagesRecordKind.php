<?php

namespace App\Domain\Drawer\Records\OutboundMessages;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\IsoTimeRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use LogicException;
use WeakMap;

/**
 * Druh záznamu `outbound_messages`: co zákazníkovi odešlo, co čeká ve frontě a co k němu nedošlo, aby řemeslník i
 * Bára věděli, co zákazník dostal (a nedostal). Hledá se v textu zprávy; filtruje se podle zákazníka (příjemce podle
 * pravidla odeslání {@see Addressee::recipient()}, ne autor místnosti), zakázky a stavu ({@see OutboundStatus}).
 *
 * Jen odchozí zprávy: příchozí zpráva zákazníka sem nepatří (jsou to jeho slova a mají vlastní cestu v rozhovoru).
 * Zpráva, kterou řemeslník vrátil dřív, než odešla, tu není, stejně jako v historii místnosti
 * ({@see OutboundStatus::retracted()}); nedoručená a stažená je i se stavem a důvodem. Text je ten, který šel zákazníkovi
 * (psala ho Bára nebo řemeslník); odkaz do portálu zůstává zástupným místem, adresu s tokenem druh nevydává.
 *
 * Čtou ho tentýž, kdo čte rozhovor se zákazníkem: každý člen firmy a Hlídač (zakladatel 9. 11. 2026: „Hlídač čte“),
 * ne jen vlastník: zpráva nejsou peníze jako faktura (ta je jen pro vlastníka), historii místnosti vidí člen v aplikaci.
 *
 * Řazení i datum řádku je čas zařazení zprávy (`created_at`).
 *
 * @implements RecordKind<RoomMessage>
 */
final readonly class OutboundMessagesRecordKind implements NothingToExclude, RecordKind
{
    public const string NAME = 'outbound_messages';

    private const string STATE = 'state';

    /** Délka začátku textu v podtitulu řádku. */
    private const int EXCERPT = 80;

    /**
     * Fakta zpráv, které vrátil dotaz ze {@see source()}, načtená naráz pro celou stránku.
     *
     * @var WeakMap<RoomMessage, OutboundMessageFacts>
     */
    private WeakMap $facts;

    public function __construct()
    {
        $this->facts = new WeakMap;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function section(): string
    {
        return 'people';
    }

    public function filters(): FilterSchema
    {
        return new FilterSchema([
            FilterSchema::PERSON => FilterSchema::reference('Zákazník, kterému zprávy šly (příjemce zprávy).'),
            FilterSchema::JOB => FilterSchema::reference('Zakázka, ke které zprávy patří.'),
            self::STATE => FilterSchema::oneOf(
                self::states(),
                'Stav zprávy: queued čeká ve frontě (okno na vrácení, tiché hodiny), dispatching se předává, sent odeslaná, delivered doručená, read přečtená, unknown nejistá (nevíme, jestli došla), failed neodešla, withdrawn stažená před odesláním.',
            ),
        ]);
    }

    public function source(Actor $actor): Builder
    {
        return RoomMessage::query()
            ->where('direction', MessageDirection::Outbound)
            ->whereNotIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::retracted()))
            ->afterQuery(function (Collection $result): void {
                /** @var list<RoomMessage> $messages */
                $messages = array_values($result->all());
                $facts = OutboundMessageFacts::load($messages);
                foreach ($messages as $message) {
                    $this->facts[$message] = $facts[$message->id];
                }
            });
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        $found = $this->filtered($text->apply($records, ['body']), $query);

        return $query->top($found, fn (RoomMessage $message) => $this->row($message));
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return $query->page($this->filtered($records, $query), fn (RoomMessage $message) => $this->row($message));
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        $message = $records->find($address->id);
        if ($message === null) {
            return null;
        }
        $facts = $this->factsOf($message);
        $timezone = $facts->timezone;
        $at = fn (?\DateTimeInterface $time): ?string => $time === null ? null : IsoTimeRange::instantIn($time, $timezone);

        return [
            'address' => $address->toString(),
            'state' => $message->status?->value,
            'status_reason' => $message->status_reason,
            'channel' => $message->channel,
            'body' => $message->body,
            'written_by' => $message->author_kind->value,
            'initiated_by' => $message->initiated_by?->value,
            'customer' => $facts->personId === null ? null : (new RecordAddress(PeopleRecordKind::NAME, $facts->personId))->toString(),
            'customer_name' => $facts->personName,
            'job' => $message->job_id === null ? null : (new RecordAddress(JobsRecordKind::NAME, $message->job_id))->toString(),
            'job_title' => $facts->jobTitle,
            'queued_at' => $at($message->created_at),
            // Samostatný čas odeslání zpráva nemá: `updated_at` je čas poslední změny stavu (odeslání, doručenka, selhání).
            'status_changed_at' => $at($message->updated_at),
            'delivered_at' => $at($message->delivered_at),
            'read_at' => $at($message->read_at),
        ];
    }

    public function rowOf(Model $record): RecordRow
    {
        return $this->row($record);
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Odchozí zpráva nenese finance ani omezení zpracování; čte ji každý, kdo čte rozhovor se zákazníkem (člen firmy, Hlídač), a vrácená zpráva i příchozí zpráva zákazníka jsou už ve zdroji druhu.';
    }

    /**
     * @return list<string>
     */
    private static function states(): array
    {
        $retracted = OutboundStatus::retracted();

        return array_values(array_map(
            fn (OutboundStatus $status) => $status->value,
            array_filter(OutboundStatus::cases(), fn (OutboundStatus $status) => ! in_array($status, $retracted, true)),
        ));
    }

    /**
     * @param  Builder<RoomMessage>  $records
     * @return Builder<RoomMessage>
     */
    private function filtered(Builder $records, RecordQuery $query): Builder
    {
        $person = $query->personId();
        if ($person !== null) {
            // Stejné pravidlo jako {@see Addressee::recipient()}: autor vstupu, na který zpráva odpovídá, jinak člověk místnosti.
            $records->whereRaw('coalesce((select i.author_person_id from room_messages i where i.id = room_messages.reply_to_id), (select r.person_id from rooms r where r.id = room_messages.room_id)) = ?', [$person]);
        }
        $job = $query->filter(FilterSchema::JOB);
        if (is_string($job)) {
            $records->where('job_id', $job);
        }
        $state = $query->filter(self::STATE);
        if (is_string($state)) {
            $records->where('status', $state);
        }

        return $records;
    }

    /** „Zpráva: Jan Novák“, pod ní kanál a začátek textu („sms: Dobrý den, v pondělí přijedu…“); stav a čas zařazení. */
    private function row(RoomMessage $message): RecordRow
    {
        $facts = $this->factsOf($message);

        return new RecordRow(
            new RecordAddress(self::NAME, $message->id),
            'Zpráva: '.($facts->personName ?? 'neznámý příjemce'),
            $message->channel.': '.Str::limit(trim($message->body), self::EXCERPT),
            $message->created_at?->toImmutable()->setTimezone($facts->timezone->name),
            $message->status?->value,
        );
    }

    private function factsOf(RoomMessage $message): OutboundMessageFacts
    {
        return $this->facts[$message] ?? throw new LogicException("Zpráva {$message->id} nepřišla z dotazu druhu, fakta nejsou načtená.");
    }
}
