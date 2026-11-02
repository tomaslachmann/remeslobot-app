<?php

namespace Tests\Support\Files;

use App\Domain\Files\Internal\Storage\ObjectStore;
use RuntimeException;

final class MemoryObjectStore implements ObjectStore
{
    /** @var array<string, string> */
    private array $objects = [];

    public function put(string $key, string $contents): void
    {
        $this->objects[$key] = $contents;
    }

    public function get(string $key): string
    {
        return $this->objects[$key] ?? throw new RuntimeException('Soubor v úložišti chybí.');
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }
}
