<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use LogicException;

/**
 * Zpráva místnosti, jak ji model vidí v historii (vrstva 5): v popisu místnosti zákaznického tahu
 * i ve složce myslícího tahu (#225) stejně, ať tutéž zprávu neukážou dvakrát jinak. Obsah od
 * zákazníka je jen hodnota s autorem a zdrojem.
 *
 * @phpstan-import-type Stored from Extraction
 *
 * @phpstan-type Envelope array{source: string, author: string, received_at: string, body: string, quarantine?: Stored, status?: string}
 */
final class HistoryEnvelope
{
    /** @return Envelope */
    public static function of(RoomMessage $message, Timezone $timezone): array
    {
        return [
            'source' => $message->channel,
            'author' => $message->author_kind->value,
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
