<?php

namespace App\Domain\Files\Content;

/** Připravený omezený stream patří volajícímu, který jej musí zavřít. */
final readonly class PreparedContent
{
    /** @param resource $stream */
    public function __construct(public mixed $stream, public string $sha256, public string $mime, public int $size) {}
}
