<?php

namespace App\Domain\Rooms\CustomerMessages;

use App\Domain\Quarantine\Extraction;
use App\Domain\Rooms\MessageDirection;
use App\Support\Text\Shortened;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Příchozí zprávy zákazníků podle ID, se zákazníkem, jedním dotazem pro celý výpis. Čte ve
 * firmě z `CompanyContext::run()` (RLS): zpráva jiné firmy tu neexistuje. Odchozí zpráva tu taky
 * není, tu zákazník nechtěl.
 *
 * Zákazník je člověk místnosti, ve které zpráva je, stejně jako u termínu téhož zákazníka; i když
 * za něj píše kontaktní osoba; tu nese zpráva zvlášť ({@see CustomerMessage::$writtenBy}). Autor je jen záloha pro místnost bez člověka. Přesunutá zpráva je
 * v místnosti člověka, takže po přiřazení místnosti nese jeho jméno.
 */
final readonly class CustomerMessages
{
    /** Kolik znaků textu nese karta i kontext; celá zpráva je v historii místnosti (moje rozhodnutí, #645). */
    public const int MAX_LENGTH = 500;

    /**
     * @param  list<string>  $ids  malými písmeny, jak je vrací databáze
     * @return array<string, CustomerMessage> podle ID zprávy; zpráva, která tu není, chybí
     */
    public function ofIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = DB::table('room_messages as m')
            ->join('rooms as r', 'r.id', '=', 'm.room_id')
            ->leftJoin('persons as p', 'p.id', '=', DB::raw('coalesce(r.person_id, m.author_person_id)'))
            ->leftJoin('persons as w', fn (JoinClause $writer) => $writer->on('w.id', '=', 'm.author_person_id')->on('w.id', '<>', 'r.person_id'))
            ->whereIn('m.id', $ids)
            ->where('m.direction', MessageDirection::Inbound->value)
            ->get(['m.id', 'm.room_id', 'm.origin_room_id', 'm.channel', 'm.created_at', 'm.body', 'm.quarantine', 'p.display_name', 'p.short_name', 'w.id as writer_id', 'w.display_name as writer_name']);
        $messages = [];
        foreach ($rows as $row) {
            /** @var object{id: string, room_id: string, origin_room_id: string|null, channel: string, created_at: string, body: string, quarantine: string|null, display_name: string|null, short_name: string|null, writer_id: string|null, writer_name: string|null} $row */
            $text = self::shortened($row->body);
            $quarantine = $row->quarantine === null ? null : json_decode($row->quarantine, true);
            $writer = $row->writer_id === null ? null : [...($row->writer_name === null ? [] : ['name' => $row->writer_name]), 'person_id' => $row->writer_id];
            $messages[$row->id] = new CustomerMessage($row->room_id, $row->origin_room_id, $row->display_name, $row->short_name, $text, $text !== $row->body, $row->channel, CarbonImmutable::parse($row->created_at), Extraction::fromStored(is_array($quarantine) ? $quarantine : null), $writer);
        }

        return $messages;
    }

    /** Prvních `$length` znaků zprávy (výchozí {@see self::MAX_LENGTH}), viz {@see Shortened}. */
    public static function shortened(string $body, int $length = self::MAX_LENGTH): string
    {
        return Shortened::to($body, $length);
    }
}
