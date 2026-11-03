<?php

namespace Tests\Support\Files;

use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use RuntimeException;

final class MemoryObjectStore implements ObjectStore
{
    /** @var array<string, string> */
    private array $objects = [];

    public function put(string $key, mixed $contents): void
    {
        if (! is_resource($contents)) {
            throw new RuntimeException('Obsah souboru musí být stream.');
        }
        $data = stream_get_contents($contents);
        $this->objects[$key] = $data !== false ? $data : throw new RuntimeException('Stream nelze přečíst.');
    }

    public function get(string $key): mixed
    {
        $data = $this->objects[$key] ?? throw new ObjectMissing('Soubor v úložišti chybí.');
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Stream nelze vytvořit.');
        }
        fwrite($stream, $data);
        rewind($stream);

        return $stream;
    }

    public function delete(string $key): void
    {
        unset($this->objects[$key]);
    }

    public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int
    {
        return 0;
    }
}
