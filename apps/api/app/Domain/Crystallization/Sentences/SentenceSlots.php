<?php

namespace App\Domain\Crystallization\Sentences;

use App\Domain\Crystallization\Rows\RowSlot;

/**
 * Sloty, které druh věty má: pole bloku mimo řádky (`who`, `time`…) a pole řádků
 * (`quantity`, `item`…). Jádro podle nich přepne blok na jiný druh věty (společné sloty
 * zůstanou) a zahodí položku okna ke slotu, který druh nemá.
 */
final readonly class SentenceSlots
{
    /** Společný slot všech druhů vět: kdo (osoba). Router ho vyplní už v prvním okně. */
    public const string WHO = 'who';

    /**
     * @param  list<string>  $fields  sloty mimo řádky
     * @param  list<string>  $rowFields  pole řádku; prázdné = druh věty řádky nemá
     */
    public function __construct(public array $fields, public array $rowFields = []) {}

    /** Patří slot s tímto klíčem druhu věty? Slot v řádku podle pole řádku. */
    public function holds(string $key): bool
    {
        $field = RowSlot::field($key);

        return $field === null ? in_array($key, $this->fields, true) : in_array($field, $this->rowFields, true);
    }
}
