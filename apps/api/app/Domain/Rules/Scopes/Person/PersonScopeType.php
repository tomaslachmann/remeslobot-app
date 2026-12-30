<?php

namespace App\Domain\Rules\Scopes\Person;

use App\Domain\Actions\Targets\EntityRef;
use App\Domain\People\Groups\PersonGroup;
use App\Domain\People\Groups\PersonGroups;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\NamesBriefly;
use App\Domain\Rules\Scopes\Resolved;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeType;
use Illuminate\Support\Str;

/** Jeden člověk firmy. `scope_id` je ID člověka; člověk jiné firmy je 404. */
final readonly class PersonScopeType implements ErasedWithPerson, NamesBriefly, ScopeType
{
    public function name(): string
    {
        return Person::ENTITY;
    }

    public function specificity(): int
    {
        return 3;
    }

    /**
     * Na sloučeného člověka dohoda nevznikne: odmítne ji stráž `person_merged` s výsledným člověkem (#1113),
     * jeho dohody převedl na výsledného krok sloučení. Zámek člověka drží do konce transakce zápisu dohody.
     */
    public function scopeId(?string $scopeId, string $companyId): string
    {
        return UnmergedPerson::share((string) $scopeId)->id;
    }

    public function erasedScopeIds(array $personIds): array
    {
        return $personIds;
    }

    /**
     * Člověk patří ke svým rolím a skupinám; sloučený k tomu, do kterého se sloučil (jeho dohody převedl krok sloučení).
     * V režimu „mluvím jen já“ povolení nedostane (rozhodl orchestrátor 5. 12. 2026), vymazaný taky ne.
     */
    public function resolve(array $ids): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));
        /** @var list<string> $merged */
        $merged = PersonMerge::query()->whereIn('from_person_id', $ids)->pluck('from_person_id')->all();
        $resolved = [];
        foreach ($merged as $id) {
            $resolved[$id] = new Resolved([new EntityRef(Person::ENTITY, PersonMerge::currentId($id))], true);
        }
        $people = array_values(Person::query()->with('roles')->whereIn('id', array_diff($ids, $merged))->get()->all());
        $groups = PersonGroups::ofAll($people);
        foreach ($people as $person) {
            $resolved[$person->id] = new Resolved([
                ...array_values($person->roles->map(fn (RoleAssignment $role): EntityRef => new EntityRef(RoleScopeType::NAME, $role->role->value))->all()),
                ...array_map(fn (PersonGroup $group): EntityRef => new EntityRef(GroupScopeType::NAME, $group->value), $groups[$person->id]),
            ], ! RoomCustomer::silentPerson($person) && $person->erased_at === null);
        }

        return $resolved;
    }

    /** Jméno a první identifikátor, ať řemeslník na kartě rozezná dva stejné jmenovce (review #1265). */
    public function label(string $scopeId): string
    {
        return Person::query()->with('identifiers')->findOrFail($scopeId)->cardLabel();
    }

    /** Jen jméno (bez jména kontakt, bez obojího popisek karty): v přehledu samostatnosti se opakuje u každé oblasti. */
    public function briefLabel(string $scopeId): string
    {
        $person = Person::query()->with('identifiers')->findOrFail($scopeId);

        return $person->shownName() ?? $person->cardLabel();
    }

    public function countsMembers(): bool
    {
        return true;
    }

    /** Literál, ať dohody nezávisí na Šuplíku, který je bude číst (review #1265 kolo 2); musí sedět na `Drawer\Records\People\PeopleRecordKind::NAME` (hlídá ScopeLabelsTest). */
    public function recordKind(): string
    {
        return 'people';
    }

    public function guide(): string
    {
        return 'jeden člověk, scope_id je jeho ID nebo adresa (people/…) z výsledku jiného nástroje.';
    }
}
