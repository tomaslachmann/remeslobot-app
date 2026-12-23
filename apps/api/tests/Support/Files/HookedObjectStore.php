<?php

namespace Tests\Support\Files;

use App\Domain\Files\Internal\Storage\ObjectStore;
use Closure;

/** Úložiště v paměti, které po každém zápisu obsahu zavolá `$afterPut`: co se stane uprostřed ukládání souboru. */
final readonly class HookedObjectStore implements ObjectStore
{
    private MemoryObjectStore $store;

    /** @param  Closure(): void  $afterPut */
    public function __construct(private Closure $afterPut)
    {
        $this->store = new MemoryObjectStore;
    }

    public function put(string $key, mixed $contents): void
    {
        $this->store->put($key, $contents);
        ($this->afterPut)();
    }

    public function get(string $key): mixed
    {
        return $this->store->get($key);
    }

    public function delete(string $key): void
    {
        $this->store->delete($key);
    }

    public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int
    {
        return 0;
    }
}
