<?php

namespace App\Domain\Files\Content;

use App\Support\Registry\Named;

interface ContentFormat extends Named
{
    public function detect(string $header, ?string $magic): bool;

    public function mime(): string;

    /** @param resource $stream */
    public function validate(mixed $stream): void;
}
