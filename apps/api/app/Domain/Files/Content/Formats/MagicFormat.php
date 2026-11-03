<?php

namespace App\Domain\Files\Content\Formats;

use App\Domain\Files\Content\ContentFormat;

abstract class MagicFormat implements ContentFormat
{
    /** @return list<string> */
    abstract protected function aliases(): array;

    public function detect(string $header, ?string $magic): bool
    {
        return $magic !== null && in_array($magic, $this->aliases(), true);
    }

    public function validate(mixed $stream): void {}
}
