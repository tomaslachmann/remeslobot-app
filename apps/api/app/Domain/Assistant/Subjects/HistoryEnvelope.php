<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\People\Person;
use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use LogicException;

/**
 * Zpráva místnosti, jak ji model vidí v historii (vrstva 5): v popisu místnosti zákaznického tahu
 * i ve složce myslícího tahu (#225) stejně, ať tutéž zprávu neukážou dvakrát jinak. Obsah od
 * zákazníka je jen hodnota s autorem a zdrojem. Odchozí zpráva, která v místnosti zákazníka šla jeho kontaktní osobě, nese
 * `to` ({@see Addressee::besideRoom()}, #137); bez něj šla zákazníkovi.
 *
 * @phpstan-import-type Stored from Extraction
 *
 * @phpstan-type Envelope array{source: string, author: string, received_at: string, body: string, quarantine?: Stored, status?: string, to?: array{contact_person: array{name?: string, person_id: string}}}
 */
final class HistoryEnvelope
{
    /**
     * Obaly zpráv `$messages` i s příjemcem, ve stejném pořadí; `$ids` přidá na začátek `id` zprávy, `$also` vlastní pole výpisu.
     *
     * @param  list<RoomMessage>  $messages
     * @param  null|Closure(RoomMessage): array<string, mixed>  $also
     * @return list<array<string, mixed>>
     */
    public static function all(array $messages, Timezone $timezone, bool $ids = false, ?Closure $also = null): array
    {
        $beside = Addressee::besideRoom($messages);

        return array_map(fn (RoomMessage $message): array => [...($ids ? ['id' => $message->id] : []), ...self::of($message, $timezone, $beside[$message->id] ?? null), ...($also === null ? [] : $also($message))], $messages);
    }

    /** @return Envelope */
    public static function of(RoomMessage $message, Timezone $timezone, ?Person $contact = null): array
    {
        return [
            'source' => $message->channel,
            'author' => $message->author_kind->value,
            ...($contact === null ? [] : ['to' => ['contact_person' => [...($contact->display_name === null ? [] : ['name' => $contact->display_name]), 'person_id' => $contact->id]]]),
            // V pásmu firmy jako `today` (#663): zpráva po půlnoci místního času má datum dalšího dne.
            'received_at' => IsoTimeRange::instantIn(self::time($message->created_at), $timezone),
            'body' => $message->body,
            // Příznak karantény i v historii (#105): historie je v systému (vrstva 5), ne v obalu vstupu.
            ...(($quarantine = $message->extraction()) === null ? [] : ['quarantine' => $quarantine->toArray()]),
            // Odchozí zpráva nese stav: čekající nebo nejistá ještě zákazníkovi nedošla (#36).
            ...($message->status === null ? [] : ['status' => $message->status->value]),
        ];
    }

    /** Čas vzniku zprávy (`created_at` z databáze). */
    public static function time(mixed $value): CarbonImmutable
    {
        return $value instanceof DateTimeInterface ? CarbonImmutable::instance($value) : throw new LogicException('Zpráva nemá čas vzniku.');
    }
}
