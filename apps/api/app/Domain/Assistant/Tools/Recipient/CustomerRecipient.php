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
 * neurčuje: rozpor, ne „nikdo“. Čte ve firmě volajícího (`CompanyContext`).
 */
final class CustomerRecipient
{
    /**
     * Jistý příjemce `[člověk, []]`, kandidáti `[null, kandidáti]` (nejvýš `$candidates`), nebo chyba volání s textem
     * `$conflict`, když `room_id` a člověk podle `person_id` nebo `name` nejsou tentýž jistý člověk.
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
        if ($customer === null) {
            return ToolOutcome::error($conflict);
        }

        return PersonTargets::certain($call, $candidates)[0]?->id === $customer->id ? [$customer, []] : ToolOutcome::error($conflict);
    }

    /** Neprázdný textový argument volání, jinak `null`. */
    private static function given(ToolCall $call, string $argument): ?string
    {
        $value = $call->input[$argument] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
