<?php

namespace Tests\Support\Files;

use App\Domain\Files\Internal\Storage\ObjectStore;
use RuntimeException;

/** Porucha zápisu nebo výmazu pro ověření obnovy po selhání. */
final class FailingObjectStore implements ObjectStore
{
    public bool $failPut = false;

    public bool $failDelete = false;

    public bool $failAfterPut = false;

    private MemoryObjectStore $inner;

    public function __construct()
    {
        $this->inner = new MemoryObjectStore;
    }

    public function put(string $key, mixed $contents): void
    {
        if ($this->failPut) {
            throw new RuntimeException('Porucha zápisu.');
        }
        $this->inner->put($key, $contents);
        if ($this->failAfterPut) {
            throw new RuntimeException('Porucha po zápisu.');
        }
    }

    public function get(string $key): mixed
    {
        return $this->inner->get($key);
    }

    public function delete(string $key): void
    {
        if ($this->failDelete) {
            throw new RuntimeException('Porucha výmazu.');
        }
        $this->inner->delete($key);
    }

    public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int
    {
        return 0;
    }
}
