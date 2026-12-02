<?php

namespace App\Domain\Assistant\ToolMemory;

use App\Domain\Assistant\AssistantTurn;
use InvalidArgumentException;

/**
 * Čí paměť nástrojů tah přehraje (#1719): ze kterých subjektů (tahy i záznamy) a pod kterými zákazníky tahu
 * (`scope_person_id`). Záznam bez zákazníka se přehraje jen ze subjektů, které zákazníka nemají (anonymní místnost).
 * Dává ho režim ({@see RemembersToolResults::toolMemoryReach()}), jádro ({@see ToolMemory}) se podle režimu ani podle
 * toho, co subjekty spojilo, nevětví. Firmu a režim hlídá jádro vždy.
 */
final readonly class ToolMemoryReach
{
    /**
     * @param  list<string>  $subjectIds  subjekty, jejichž tahy a záznamy se přehrají (subjekt tahu mezi nimi)
     * @param  list<string>  $personIds  zákazníci záznamu, kteří se přehrají
     * @param  list<string>  $withoutPerson  subjekty z `$subjectIds`, ze kterých se přehraje i záznam bez zákazníka
     */
    public function __construct(public array $subjectIds, public array $personIds, public array $withoutPerson)
    {
        if ($subjectIds === [] || array_diff($withoutPerson, $subjectIds) !== []) {
            throw new InvalidArgumentException('Dosah paměti nástrojů potřebuje subjekt tahu a jen své subjekty bez zákazníka.');
        }
    }

    /** Jen subjekt tahu a jen záznamy pod zákazníkem `$personId` (`null` = bez zákazníka). */
    public static function exact(AssistantTurn $turn, ?string $personId): self
    {
        return $personId === null ? new self([$turn->subjectId], [], [$turn->subjectId]) : new self([$turn->subjectId], [$personId], []);
    }
}
