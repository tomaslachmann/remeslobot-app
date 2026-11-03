<?php

namespace App\Domain\Files\Content;

use App\Domain\Files\FileRejected;
use App\Support\Registry\Named;

interface ContentFormat extends Named
{
    public function detect(string $header, ?string $magic): bool;

    public function mime(): string;

    /**
     * @param  resource  $stream
     *
     * @throws FileRejected obsah neodpovídá formátu
     */
    public function validate(mixed $stream): void;
}
