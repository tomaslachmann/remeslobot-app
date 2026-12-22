<?php

namespace App\Domain\Rules\Scopes\Person;

use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\PersonCustomer;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\NamesBriefly;
use App\Domain\Rules\Scopes\ScopeType;

/** Jeden člověk firmy. `scope_id` je ID člověka; člověk jiné firmy je 404. */
final readonly class PersonScopeType implements ErasedWithPerson, NamesBriefly, ScopeType
{
    public const string NAME = 'person';

    public function name(): string
    {
        return self::NAME;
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

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return $target->personId === $scopeId;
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

    public function customerId(?string $scopeId): ?string
    {
        return $scopeId === null ? null : PersonCustomer::of($scopeId);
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
