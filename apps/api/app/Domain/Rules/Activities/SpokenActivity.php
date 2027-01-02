<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rules\Authorization\Act;

/** Činnost, která má na kartě s víc dohodami vlastní slova pro to, co se bude dít; ostatní karta řekne kanonickou větou. */
interface SpokenActivity extends OptionalActivity
{
    /** Co bude Bára dělat, když činnost platí. */
    public function does(TradesmanAddress $address): string;

    /**
     * Úkony, kterými činnost dává něco ven, stejné, o jakých pak rozhodují dohody při práci. Ve firmě z kontextu.
     *
     * @return non-empty-list<Act>
     */
    public function acts(): array;

    /** Všechny {@see self::acts()} udělá Bára bez ptaní. */
    public function actsAlone(TradesmanAddress $address): string;

    /** Navíc o nich nedává vědět; věta řekne i to, kdy se přesto ozve. */
    public function staysSilent(TradesmanAddress $address): string;
}
