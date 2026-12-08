<?php

namespace App\Domain\People\Internal;

use App\Domain\Actions\ActionContext;
use App\Domain\People\Events\PersonCreated;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Events\PersonIdentifierRemoved;
use App\Domain\People\Events\PersonNamed;
use App\Domain\People\Events\PersonRoleAdded;
use App\Domain\People\Events\PersonRoleRemoved;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\IdentifierTaken;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\People\Person;
use App\Domain\People\PersonKind;
use App\Domain\People\Roles\PersonRole;
use App\Support\Database\TransactionLock;

/**
 * Zápisy do agregátu člověka, společné pro akce modulu. Každý zápis zaznamená svou
 * událost; verzi agregátu posouvá akce, která mění existujícího člověka.
 *
 * Pořadí zámků v akci: nejdřív zámky identifikátorů ({@see self::lockIdentifiers()},
 * seřazené), pak řádek člověka (`LockedAggregate`). Párování odesílatele drží zámek
 * identifikátoru a člověka nezamyká, takže na sebe akce nečekají křížem.
 */
final class PersonRecords
{
    private const string LOCK_SCOPE = 'person_identifier';

    public static function create(ActionContext $context, PersonKind $kind, ?string $displayName): Person
    {
        $person = Person::query()->create([
            'kind' => $kind,
            'display_name' => $displayName,
        ]);
        $context->record(PersonCreated::class, $person->id, ['kind' => $kind->value]);
        // Člověk bez jména (neznámé číslo) událost nemá, takže kvůli němu model nikdo nevolá.
        if ($displayName !== null) {
            $context->record(PersonNamed::class, $person->id);
        }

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
     * Odebere roli; ostatní role platí dál. Roli, kterou člověk nemá, nic nezmění. Řádek se maže,
     * role nemá platnost ani historii mimo log událostí.
     *
     * @return bool jestli role ubyla
     */
    public static function removeRole(ActionContext $context, Person $person, PersonRole $role): bool
    {
        if ($person->roles()->where('role', $role)->delete() === 0) {
            return false;
        }
        $context->record(PersonRoleRemoved::class, $person->id, ['role' => $role->value]);

        return true;
    }

    /**
     * Zamkne identifikátory do konce transakce v pevném pořadí: souběžné zápisy a párování
     * téže hodnoty jdou za sebou, takže stejné číslo nezaloží dva lidi. Volá se před
     * hledáním podle identifikátoru i před zámkem řádku člověka.
     *
     * @param  list<Identifier>  $identifiers
     * @return list<Identifier> bez opakování, v pořadí zamykání
     */
    public static function lockIdentifiers(ActionContext $context, array $identifiers): array
    {
        $unique = [];
        foreach ($identifiers as $identifier) {
            $unique["{$identifier->type}:{$identifier->value}"] = $identifier;
        }
        ksort($unique, SORT_STRING);

        foreach (array_keys($unique) as $key) {
            TransactionLock::acquire(self::LOCK_SCOPE, "{$context->companyId()}:{$key}");
        }

        return array_values($unique);
    }

    /**
     * Přidá identifikátor zamčený přes {@see self::lockIdentifiers()}. Když už ho člověk má,
     * nic nezmění; když patří jinému člověku, odmítne ({@see IdentifierTaken}).
     *
     * @return bool jestli identifikátor přibyl
     *
     * @throws IdentifierTaken
     */
    public static function addIdentifier(ActionContext $context, Person $person, Identifier $identifier): bool
    {
        $owner = PersonIdentifier::query()
            ->where('type', $identifier->type)
            ->where('value_normalized', $identifier->value)
            ->value('person_id');

        if (is_string($owner)) {
            return $owner === $person->id ? false : throw IdentifierTaken::by($identifier, $owner);
        }

        $added = $person->identifiers()->create([
            'type' => $identifier->type,
            'value_normalized' => $identifier->value,
        ]);
        $context->record(PersonIdentifierAdded::class, $person->id, ['identifier_id' => $added->id, 'type' => $identifier->type]);

        return true;
    }

    /**
     * Odebere identifikátor zamčený přes {@see self::lockIdentifiers()}. Když ho člověk nemá (ani když patří
     * jinému), nic nezmění. Řádek se maže; příchozí zprávy, které z něj přišly, zůstávají a odkaz na něj
     * ztratí (`room_messages.sender_identifier_id` je `on delete set null`).
     *
     * @return bool jestli identifikátor ubyl
     */
    public static function removeIdentifier(ActionContext $context, Person $person, Identifier $identifier): bool
    {
        $removed = $person->identifiers()
            ->where('type', $identifier->type)
            ->where('value_normalized', $identifier->value)
            ->first();
        if ($removed === null) {
            return false;
        }
        $removed->delete();
        $context->record(PersonIdentifierRemoved::class, $person->id, ['identifier_id' => $removed->id, 'type' => $identifier->type]);

        return true;
    }
}
