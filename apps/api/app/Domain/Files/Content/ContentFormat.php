<?php

namespace App\Domain\Files\Content;

use App\Domain\Files\FileRejected;
use App\Support\Registry\Named;

interface ContentFormat extends Named
{
    /** Může jít o tento formát podle začátku souboru? */
    public function detect(string $header, ?string $magic): bool;

    /**
     * Je to opravdu tento formát podle celého obsahu? Rozhoduje mezi formáty se stejným začátkem (Word a Excel jsou
     * oba ZIP). Stream je na začátku a volající ho pak přetočí.
     *
     * @param  resource  $stream
     */
    public function recognizes(mixed $stream): bool;

    public function mime(): string;

    /**
     * @param  resource  $stream
     *
     * @throws FileRejected obsah neodpovídá formátu
     */
    public function validate(mixed $stream): void;
}
