<?php

namespace App\Domain\Rules\Scopes\Person;

use App\Domain\Actions\AggregateLookup;
use App\Domain\People\Person;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;

/** Jeden člověk firmy. `scope_id` je ID člověka; člověk jiné firmy je 404. */
final readonly class PersonScopeType implements ScopeType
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

    public function scopeId(?string $scopeId, string $companyId): string
    {
        return AggregateLookup::find(Person::class, (string) $scopeId)->id;
    }

    public function covers(string $scopeId, RuleTarget $target): bool
    {
        return $target->personId === $scopeId;
    }

    /** Jméno a první identifikátor, ať řemeslník na kartě rozezná dva stejné jmenovce (review #1265). */
    public function label(string $scopeId): string
    {
        $person = Person::query()->with('identifiers')->findOrFail($scopeId);

        return implode(', ', array_filter([$person->display_name, $person->shownIdentifier()], fn (?string $part) => $part !== null)) ?: 'člověk bez jména a kontaktu';
    }

    public function customerId(?string $scopeId): ?string
    {
        return $scopeId === null ? null : AggregateLookup::find(Person::class, $scopeId)->id;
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
