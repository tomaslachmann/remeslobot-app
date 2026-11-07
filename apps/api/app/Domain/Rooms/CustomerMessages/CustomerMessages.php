<?php

namespace App\Domain\Rooms\CustomerMessages;

use App\Domain\Rooms\MessageDirection;
use Illuminate\Support\Facades\DB;

/**
 * Příchozí zprávy zákazníků podle ID, s tím, kdo je napsal, jedním dotazem pro celý výpis. Čte ve
 * firmě z `CompanyContext::run()` (RLS): zpráva jiné firmy tu neexistuje. Odchozí zpráva tu taky
 * není, tu zákazník nechtěl.
 *
 * Člověk je autor zprávy (i kontaktní osoba), jinak člověk místnosti: zpráva ze skrytého čísla
 * autora nemá a po přiřazení místnosti je v místnosti člověka.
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
            ->leftJoin('persons as p', 'p.id', '=', DB::raw('coalesce(m.author_person_id, r.person_id)'))
            ->whereIn('m.id', $ids)
            ->where('m.direction', MessageDirection::Inbound->value)
            ->get(['m.id', 'm.room_id', 'm.origin_room_id', 'm.body', 'p.display_name', 'p.short_name']);
        $messages = [];
        foreach ($rows as $row) {
            /** @var object{id: string, room_id: string, origin_room_id: string|null, body: string, display_name: string|null, short_name: string|null} $row */
            $text = self::shortened($row->body);
            $messages[$row->id] = new CustomerMessage($row->room_id, $row->origin_room_id, $row->display_name, $row->short_name, $text, $text !== $row->body);
        }

        return $messages;
    }

    /** Prvních {@see self::MAX_LENGTH} znaků, jak je vidí člověk: řez nerozdělí písmeno ani emoji. */
    private static function shortened(string $body): string
    {
        $text = grapheme_substr($body, 0, self::MAX_LENGTH);

        return $text === false ? mb_substr($body, 0, self::MAX_LENGTH) : $text;
    }
}
