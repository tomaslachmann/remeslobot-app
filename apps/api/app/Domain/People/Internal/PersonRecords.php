<?php

namespace App\Domain\People\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ConflictException;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonRoleAdded;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;
use App\Support\Database\TransactionLock;

/**
 * Zápisy do agregátu člověka, společné pro akce modulu. Každý zápis zaznamená svou
 * událost; verzi agregátu posouvá akce, která mění existujícího člověka.
 */
final class PersonRecords
{
    public static function create(ActionContext $context, PersonKind $kind, ?string $displayName): Person
    {
        $person = Person::query()->create([
            'kind' => $kind,
            'display_name' => $displayName,
        ]);
        $context->record(PersonCreated::class, $person->id, ['kind' => $kind->value]);

        return $person;
    }

    /**
     * Přidá roli; další role platí vedle předchozích. Roli, kterou už má, nepřidá znovu.
     *
     * @return bool jestli role přibyla
     */
    public static function addRole(ActionContext $context, Person $person, PersonRole $role): bool
    {
        if ($person->roles()->where('role', $role)->exists()) {
            return false;
        }

        $person->roles()->create(['role' => $role]);
        $context->record(PersonRoleAdded::class, $person->id, ['role' => $role->value]);

        return true;
    }

    /**
     * Zamkne identifikátor do konce transakce: souběžné zápisy a párování téže hodnoty
     * jdou za sebou, takže stejné číslo nezaloží dva lidi. Párování ho volá před hledáním;
     * víc identifikátorů v jedné akci zamykej v pořadí podle {@see self::sortKey()}.
     */
    public static function lockIdentifier(ActionContext $context, Identifier $identifier): void
    {
        TransactionLock::acquire('person_identifier:'.$context->companyId().':'.self::sortKey($identifier));
    }

    public static function sortKey(Identifier $identifier): string
    {
        return $identifier->type.':'.$identifier->value;
    }

    /**
     * Přidá identifikátor (pod zámkem z {@see self::lockIdentifier()}). Když už ho člověk má,
     * nic nezmění; když patří jinému člověku, je to konflikt (sloučení lidí jen potvrzením).
     *
     * @return bool jestli identifikátor přibyl
     */
    public static function addIdentifier(ActionContext $context, Person $person, Identifier $identifier): bool
    {
        self::lockIdentifier($context, $identifier);
        $owner = PersonIdentifier::query()
            ->where('type', $identifier->type)
            ->where('value_normalized', $identifier->value)
            ->value('person_id');

        if ($owner !== null) {
            return $owner === $person->id ? false : throw new ConflictException("Identifikátor druhu {$identifier->type} už patří jinému člověku.");
        }

        $added = $person->identifiers()->create([
            'type' => $identifier->type,
            'value_normalized' => $identifier->value,
        ]);
        $context->record(PersonIdentifierAdded::class, $person->id, ['identifier_id' => $added->id, 'type' => $identifier->type]);

        return true;
    }
}
