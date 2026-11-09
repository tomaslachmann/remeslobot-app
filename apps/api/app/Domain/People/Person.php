<?php

namespace App\Domain\People;

use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Roles\RoleAssignment;
use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Člověk (CONTEXT: Člověk): kdokoli, s kým řemeslník pracovně jedná, osoba i firma.
 * Kořen agregátu: role a identifikátory k němu patří a mění se jen akcemi modulu.
 *
 * @property string $id
 * @property string $company_id
 * @property PersonKind $kind
 * @property string|null $display_name
 * @property string|null $short_name krátké jméno od modelu („Horáková“); chybí, dokud ho nikdo nedodal
 * @property string|null $initial iniciála od modelu („H“)
 * @property array{genitive: string, dative: string, accusative: string, instrumental: string}|null $name_forms pády krátkého jména od modelu
 * @property ReplyMode $reply_mode
 * @property int $version
 * @property-read Collection<int, RoleAssignment> $roles
 * @property-read Collection<int, PersonIdentifier> $identifiers
 */
final class Person extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'persons';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'kind' => PersonKind::class,
            'name_forms' => 'array',
            'reply_mode' => ReplyMode::class,
            'version' => 'integer',
        ];
    }

    /**
     * @return HasMany<RoleAssignment, $this>
     */
    public function roles(): HasMany
    {
        return $this->hasMany(RoleAssignment::class);
    }

    /**
     * @return HasMany<PersonIdentifier, $this>
     */
    public function identifiers(): HasMany
    {
        return $this->hasMany(PersonIdentifier::class);
    }

    /**
     * Dosadí krátké jméno, iniciálu a tvary od modelu (#458). Ukládá je akce modulu.
     * TODO(#296): výmaz člověka vyprázdní i `short_name`, `initial` a `name_forms`, jsou to osobní údaje (ADR 0040).
     */
    public function applyNameForms(NameForms $forms): void
    {
        $this->short_name = $forms->shortName;
        $this->initial = $forms->initial;
        $this->name_forms = $forms->cases;
    }

    /**
     * Jak člověka pojmenovat, když jméno nemá: jméno, jinak identifikátor, kterým se ukáže
     * v aplikaci; `null`, když nemá ani jedno. Jediné místo pro „komu“ ve faktech o kartě (#805,
     * #824). Hromadně načti `identifiers` předem.
     */
    public function shownName(): ?string
    {
        return $this->display_name ?? $this->shownIdentifier();
    }

    /**
     * Identifikátor, kterým se člověk bez jména ukáže v aplikaci (první, který dostal), v zápisu
     * pro čtení; `null`, když žádný nemá. Hromadně načti `identifiers` předem.
     */
    public function shownIdentifier(): ?string
    {
        return $this->shownIdentifiers()[0]['value'] ?? null;
    }

    /**
     * Všechny identifikátory člověka v zápisu pro čtení, od prvního, který dostal. Hromadně načti
     * `identifiers` předem.
     *
     * @return list<array{type: string, value: string}>
     */
    public function shownIdentifiers(): array
    {
        $types = app(IdentifierTypes::class);

        return array_values($this->identifiers->sortBy([['created_at', 'asc'], ['id', 'asc']])
            ->map(fn (PersonIdentifier $identifier) => ['type' => $identifier->type, 'value' => $types->get($identifier->type)->shown($identifier->value_normalized)])
            ->all());
    }
}
