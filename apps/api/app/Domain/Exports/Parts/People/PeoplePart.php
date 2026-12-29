<?php

namespace App\Domain\Exports\Parts\People;

use App\Domain\Actions\Actor;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\Roles\RoleAssignment;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Lidé firmy s identifikátory a fakturačními údaji (#1621), `people.json`. Identifikátory jsou v uloženém tvaru
 * (E.164, e-mail), ne v zápisu pro čtení.
 *
 * Sloučený člověk není další záznam ({@see PersonMerge}): jeho adresu nese výsledný v `previous_addresses`. Z vymazaného
 * člověka (#296) je tu jen kostra s `erased_at`, aby na ni odkazy ze zakázek vedly; údaje v ní už databáze nemá.
 */
final readonly class PeoplePart implements ExportPart
{
    public function name(): string
    {
        return 'people';
    }

    public function title(): string
    {
        return 'Lidé';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('people.json', (new RecordsFile($system))->add(
            fn () => PersonMerge::withoutMerged(Person::query()->with(['identifiers', 'roles'])),
            function (Collection $people, Timezone $timezone): array {
                // Do koho se někdo sloučil, řekne jeden dotaz na dávku; celý řetěz se čte jen u těch pár lidí.
                $merged = PersonMerge::query()->whereIn('into_person_id', $people->modelKeys())->pluck('into_person_id')->flip();

                return array_values($people->map(fn (Person $person) => self::record($person, $merged->has($person->id) ? PersonMerge::mergedInto($person->id) : [], $timezone))->all());
            },
        )->json());
    }

    /**
     * @param  list<string>  $previousIds  lidé, kteří se do tohoto sloučili
     * @return array<string, mixed>
     */
    private static function record(Person $person, array $previousIds, Timezone $timezone): array
    {
        $unverified = $person->unverified_contacts ?? [];

        return [
            'address' => RecordsFile::address(PeopleRecordKind::NAME, $person->id),
            'previous_addresses' => array_map(fn (string $id) => RecordsFile::address(PeopleRecordKind::NAME, $id), $previousIds),
            'kind' => $person->kind->value,
            'name' => $person->display_name,
            ...$person->nameShapes(),
            'gender' => $person->gender?->value,
            'vocative' => $person->vocative,
            'roles' => array_values($person->roles->map(fn (RoleAssignment $role) => $role->role->value)->sort()->all()),
            'identifiers' => array_values($person->identifiers->sortBy([['created_at', 'asc'], ['id', 'asc']])->map(fn (PersonIdentifier $identifier) => [
                'type' => $identifier->type,
                'value' => $identifier->value_normalized,
                'verified' => $identifier->verified,
            ])->all()),
            'unverified_contacts' => array_map(fn (string $type, string $value) => ['type' => $type, 'value' => $value], array_keys($unverified), array_values($unverified)),
            'billing' => BillingDetails::of($person)->shown(),
            'reply_mode' => $person->reply_mode->value,
            'preferred_channel' => $person->preferred_channel,
            'contact_refused' => $person->contact_refused,
            'created_at' => RecordsFile::instant($person->created_at, $timezone),
            'erased_at' => RecordsFile::instant($person->erased_at, $timezone),
        ];
    }
}
