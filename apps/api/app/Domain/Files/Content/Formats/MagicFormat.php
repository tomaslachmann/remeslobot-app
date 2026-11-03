<?php

namespace App\Domain\Files\Content\Formats;

use App\Domain\Files\Content\ContentFormat;
use App\Domain\Files\FileRejected;

abstract class MagicFormat implements ContentFormat
{
    /** @return list<string> */
    abstract protected function aliases(): array;

    public function detect(string $header, ?string $magic): bool
    {
        return $magic !== null && in_array($magic, $this->aliases(), true);
    }

    /** @throws FileRejected formát s kontrolou obsahu odmítne neplatný obsah */
    public function validate(mixed $stream): void {}
}
