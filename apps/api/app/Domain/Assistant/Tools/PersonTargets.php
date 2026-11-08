<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\People\Person;
use App\Domain\People\PersonSearch;
use Illuminate\Support\Str;

/**
 * Koho nástroj myslí: `person_id` z předchozího výsledku, jinak lidé podle jména `name` z volání.
 * Sdílí ho nástroje, které model posílá s člověkem podle jména (`visits`, `person_contact`,
 * `name_person`). Volá se v kontextu firmy.
 */
final class PersonTargets
{
    /** Schéma vstupu nástroje, který čte o člověku podle jména. */
    public const string INPUT_SCHEMA = '{"type":"object","properties":{"name":{"type":"string","maxLength":120,"description":"Jméno zákazníka v 1. pádě."},'
        .'"person_id":{"type":"string","description":"ID zákazníka z předchozího výsledku, když se jménem shodovalo víc lidí."}},"required":["name"]}';

    /**
     * @return list<Person>
     */
    public static function of(ToolCall $call, int $limit): array
    {
        $id = $call->input['person_id'] ?? null;

        if (is_string($id) && $id !== '') {
            $person = Str::isUuid($id) ? Person::query()->find($id) : null;

            return $person === null ? [] : [$person];
        }

        return app(PersonSearch::class)->byName(is_string($call->input['name'] ?? null) ? $call->input['name'] : '', $limit);
    }

    /**
     * Výsledek pro model, když jméno člověka neurčuje jistě: zeptá se, kterého řemeslník myslí.
     * Dva lidé se stejným jménem se liší krátkým jménem nebo identifikátorem.
     *
     * @param  list<Person>  $people
     */
    public static function candidates(string $tool, array $people): ToolOutcome
    {
        return SourcedResult::of($tool, ['candidates' => array_map(fn (Person $person) => [
            'person_id' => $person->id,
            'name' => $person->display_name,
            'short_name' => $person->short_name,
            'identifier' => $person->shownIdentifier(),
        ], $people)]);
    }
}
