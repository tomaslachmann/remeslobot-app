<?php

namespace App\Domain\Ai\Stream;

/**
 * Spojení s poskytovatelem se uprostřed odpovědi přerušilo a volání začíná znovu od začátku (#83).
 * Co z odpovědi zatím přišlo, neplatí a příjemce to zahodí; další události patří novému pokusu.
 * Zůstává uvnitř API (aplikace ani gateway ji nedostanou), proto ve slovníku `events/model.json` není.
 */
final readonly class Restarted implements Event
{
    public function payload(): array
    {
        return ['type' => 'restarted'];
    }
}
