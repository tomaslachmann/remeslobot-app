<?php

namespace App\Domain\Assistant\Tools\Recipient;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\People\Person;
use App\Domain\Rooms\RoomCustomer;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Komu jde zpráva zákazníkovi, kterou Bára píše z rozhovoru s řemeslníkem (#631, #1183, #1997): příjemce je vždy
 * z databáze, model žádnou adresu ani kanál nedodává. Určí ho zákazník místnosti `room_id` (i přesměrované), jinak
 * člověk podle {@see PersonTargets::certain()} (`person_id`, číslo nebo e-mail přesnou shodou, celé jméno). Místnost,
 * která ve firmě není nebo nemá člověka, neurčuje nikoho. Nese-li volání vedle `room_id` i `person_id` nebo `name`, musí
 * obojí dát téhož jistého člověka; jinak selže zavřeně a zpráva nejde nikomu. Platí i pro místnost, která nikoho
 * neurčuje: rozpor, ne „nikdo“. Čte ve firmě volajícího (`CompanyContext`). Pole schématu, kterými ho model určí, jsou
 * tady jednou pro oba nástroje (`write_customer` i `draft_customer_message`, návrh #2064 díl 2).
 */
final class CustomerRecipient
{
    /** Za `%s` v textu rozporu, když místnost nikomu z firmy nepatří. */
    public const string NOBODY = 'žádný';

    private const string NAME_DESCRIPTION = 'Celé jméno člověka v 1. pádě, nebo tolik z něj, kolik řemeslník řekl. Když řekl číslo nebo e-mail, ten. U zákazníka bez jména sem dej jeho číslo, nebo pole vynech a pošli person_id či room_id.';

    private const string PERSON_DESCRIPTION = 'ID člověka z výsledku s kandidáty, tohoto tahu i dřívějšího, nebo jeho adresa people/… z řádku či záznamu šuplíku. Smí to být i kontaktní osoba zakázky: je u zprávy ve written_by nebo u zakázky v contacts.';

    private const string ROOM_DESCRIPTION = 'ID místnosti zákazníka (room_id), jak ho máš u zprávy řemeslníka nebo v rozhovoru. Diktuje-li z místnosti, jde zpráva jejímu zákazníkovi, i když nemá jméno.';

    /**
     * Pole schématu, kterými model určí zákazníka z rozhovoru s řemeslníkem; čte je {@see of()}.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        return [
            'name' => ['type' => 'string', 'maxLength' => 120, 'description' => self::NAME_DESCRIPTION],
            'person_id' => ['type' => 'string', 'description' => self::PERSON_DESCRIPTION],
            'room_id' => ['type' => 'string', 'description' => self::ROOM_DESCRIPTION],
        ];
    }

    /**
     * Jistý příjemce `[člověk, []]`, kandidáti `[null, kandidáti]` (nejvýš `$candidates`), nebo chyba volání s textem
     * `$conflict`, když `room_id` a člověk podle `person_id` nebo `name` nejsou tentýž jistý člověk. Obsahuje-li `$conflict`
     * `%s`, dostane za něj, komu místnost patří ({@see Person::shownName()}), ať model ví, koho room_id určuje (živá
     * zkouška #2142: bez toho poslal místnost diktátu místo jmenovaného člověka).
     *
     * @return array{0: ?Person, 1: list<Person>}|ToolOutcome
     */
    public static function of(ToolCall $call, int $candidates, string $conflict): array|ToolOutcome
    {
        $room = self::given($call, 'room_id');
        if ($room === null) {
            return PersonTargets::certain($call, $candidates);
        }
        try {
            $personId = RoomCustomer::of($room);
        } catch (ModelNotFoundException) {
            $personId = null;
        }
        $customer = $personId === null ? null : Person::query()->find($personId);
        if (self::given($call, 'person_id') === null && self::given($call, 'name') === null) {
            return [$customer, []];
        }
        $refused = ToolOutcome::error(sprintf($conflict, $customer?->shownName() ?? self::NOBODY));
        if ($customer === null) {
            return $refused;
        }

        return PersonTargets::certain($call, $candidates)[0]?->id === $customer->id ? [$customer, []] : $refused;
    }

    /** Neprázdný textový argument volání, jinak `null`. */
    private static function given(ToolCall $call, string $argument): ?string
    {
        $value = $call->input[$argument] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
