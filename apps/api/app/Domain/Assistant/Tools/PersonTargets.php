<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Ai\ToolCall;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
use App\Domain\People\PersonSearch;
use Illuminate\Support\Str;

/**
 * Koho nástroj myslí: `person_id` z předchozího výsledku (holé ID, nebo adresa záznamu `people/{id}`
 * z řádku či záznamu šuplíku, #1183), jinak lidé podle jména `name` z volání.
 * Sdílí ho nástroje, které model posílá s člověkem podle jména. Volá se v kontextu firmy.
 */
final class PersonTargets
{
    /** Schéma vstupu nástroje, který čte o člověku: podle jména, nebo podle `person_id` z výsledku (i z dřívějšího tahu). */
    public const string INPUT_SCHEMA = '{"type":"object","properties":{"name":{"type":"string","maxLength":120,"description":"Jméno člověka v 1. pádě. S person_id ho nepotřebuješ."},'
        .'"person_id":{"type":"string","description":"ID člověka z výsledku, tohoto tahu i dřívějšího, nebo adresa people/…; stačí samotné, bez nového hledání."}}}';

    /** Pro model, když `person_id` z dřívějška nikoho ve firmě neurčuje; jmenuje čtecí nástroj, ze kterého se ID bere. */
    private const string UNKNOWN_ID = 'Takový člověk už mezi lidmi firmy není, nebo to ID nepochází z výsledku nástroje. Nic se neudělalo. '
        .'Najdi ho znovu přes %s (jméno do query, kinds people) a ID vezmi z řádku výsledku.';

    /** První věta pro model, když jménu nikdo neodpovídá; na co se řemeslníka zeptat, se podle nástroje liší. */
    public const string NO_MATCH = 'Nikoho takového mezi lidmi firmy nemáš.';

    /** Pro model, když jménu v rozhovoru s řemeslníkem nikdo neodpovídá. */
    public const string NOBODY = self::NO_MATCH.' Zeptej se řemeslníka, koho myslí.';

    /**
     * @return list<Person>
     */
    public static function of(ToolCall $call, int $limit): array
    {
        if (self::personId($call) !== null) {
            $person = self::byId($call);

            return $person === null ? [] : [$person];
        }

        return app(PersonSearch::class)->byName(is_string($call->input['name'] ?? null) ? $call->input['name'] : '', $limit);
    }

    /**
     * Člověk z ID v poli `$field` volání ({@see self::personId()}); `null`, když pole nikoho ve firmě neurčuje.
     * Staré ID sloučeného člověka (z dřívějšího výsledku) vede na výsledného (#1113).
     */
    public static function byId(ToolCall $call, string $field = 'person_id'): ?Person
    {
        $id = self::personId($call, $field);

        return $id === null || $id === '' ? null : Person::query()->find(PersonMerge::currentId($id));
    }

    /**
     * Lidé z pole ID `$field` volání, každý jednou ({@see self::byId()}); chybějící nebo prázdné pole je prázdný seznam.
     * `null`, když některá hodnota nikoho ve firmě neurčuje: volající pak nic neudělá, místo aby člověka tiše vynechal.
     *
     * @return list<Person>|null
     */
    public static function allById(ToolCall $call, string $field): ?array
    {
        $given = $call->input[$field] ?? [];
        $people = [];
        foreach (is_array($given) ? $given : [$given] as $value) {
            $id = self::idIn($value);
            $person = $id === null || $id === '' ? null : Person::query()->find(PersonMerge::currentId($id));
            if ($person === null) {
                return null;
            }
            $people[$person->id] = $person;
        }

        return array_values($people);
    }

    /**
     * Koho volání určuje jistě: `person_id`, telefon nebo e-mail přesnou shodou, nebo celé jméno. Část
     * jména by mohla mířit na někoho jiného („Novák“ najde i Marii Novákovou), proto jedna shoda
     * podle části jména jistotou není. Vrátí `[člověk, []]`, nebo `[null, kandidáti]`.
     *
     * @return array{0: ?Person, 1: list<Person>}
     */
    public static function certain(ToolCall $call, int $limit): array
    {
        $byId = self::personId($call) !== null;
        $name = is_string($call->input['name'] ?? null) ? trim($call->input['name']) : '';
        // Přesný identifikátor má přednost: číslo může být i částí jména někoho jiného.
        $byIdentifier = $byId ? null : app(PersonLookup::class)->byAnyIdentifier($name);
        if ($byIdentifier !== null) {
            return [$byIdentifier, []];
        }
        $people = self::of($call, $limit);

        return count($people) === 1 && ($byId || $people[0]->display_name === $name) ? [$people[0], []] : [null, $people];
    }

    /**
     * ID člověka z `$field`: holé ID, nebo adresa záznamu druhu `people`, jak ji model viděl u řádku
     * nebo v záznamu šuplíku ({@see RecordAddress::idOf()}). `null`, když volání pole nemá; `''`, když
     * v něm je něco jiného, a volání tak nikoho neurčuje.
     */
    public static function personId(ToolCall $call, string $field = 'person_id'): ?string
    {
        return self::idIn($call->input[$field] ?? null);
    }

    /** ID člověka z jedné hodnoty vstupu, stejně jako {@see self::personId()}. */
    private static function idIn(mixed $value): ?string
    {
        $id = is_string($value) ? trim($value) : '';

        if ($id === '' || Str::isUuid($id)) {
            return $id === '' ? null : $id;
        }

        return RecordAddress::idOf($id, PeopleRecordKind::NAME) ?? '';
    }

    /**
     * Chyba pro model, když volání nese `person_id`, ale `$found` (koho volání určilo) je prázdné: člověk mezi tahy zanikl,
     * nebo ID model vymyslel. Jmenuje čtecí nástroj `$reader`, kterým ho najde, a tah pokračuje. Jinak `null`.
     *
     * @param  list<Person>  $found
     */
    private static function unknownId(ToolCall $call, array $found, string $reader): ?ToolOutcome
    {
        return $found !== [] || self::personId($call) === null ? null : ToolOutcome::error(sprintf(self::UNKNOWN_ID, $reader));
    }

    /**
     * Adresy lidí, kterých se výsledek nástroje týká ({@see ToolOutcome::touching()}).
     *
     * @param  list<Person>  $people
     * @return list<RecordAddress>
     */
    public static function addresses(array $people): array
    {
        return array_map(fn (Person $person): RecordAddress => new RecordAddress(PeopleRecordKind::NAME, $person->id), $people);
    }

    /**
     * Výsledek pro model, když volání nikoho neurčilo jistě: nikdo takový není, nebo kandidáti a co dál.
     * `$call` a `$reader` jako u {@see self::single()}.
     *
     * @param  list<Person>  $candidates
     */
    public static function unresolved(string $tool, array $candidates, string $next, ?ToolCall $call = null, ?string $reader = null): ToolOutcome
    {
        return ($call === null || $reader === null ? null : self::unknownId($call, $candidates, $reader)) ?? new ToolOutcome($candidates === [] ? self::NOBODY : self::candidates($tool, $candidates)->text."\n\n".$next);
    }

    /**
     * Jediný člověk z `$people`, jinak výsledek pro model: nikdo takový není (`$ask` je věta, na co se
     * řemeslníka zeptat), nebo kandidáti, ze kterých se doptá.
     *
     * Když volání nese `person_id`, které nikoho neurčuje, a nástroj předá `$call` a čtecí nástroj `$reader`, je výsledkem
     * chyba s jeho jménem ({@see self::unknownId()}); jádro samo žádný modul nejmenuje.
     *
     * @param  list<Person>  $people
     */
    public static function single(string $tool, array $people, string $ask, ?ToolCall $call = null, ?string $reader = null): Person|ToolOutcome
    {
        return match (count($people)) {
            0 => ($call === null || $reader === null ? null : self::unknownId($call, $people, $reader)) ?? new ToolOutcome(self::NO_MATCH.' '.$ask),
            1 => $people[0],
            default => self::candidates($tool, $people),
        };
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
