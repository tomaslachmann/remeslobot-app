<?php

namespace App\Domain\Files\Internal\Storage;

use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

/** Disk není veřejný; klíč sestavuje pouze modul souborů. */
final readonly class LocalObjectStore implements ObjectStore
{
    public function __construct(private Filesystem $disk) {}

    public function put(string $key, string $contents): void
    {
        if (! $this->disk->put($key, $contents)) {
            throw new RuntimeException('Soubor se nepodařilo uložit.');
        }
    }

    public function get(string $key): string
    {
        if (! $this->disk->exists($key)) {
            throw new RuntimeException('Soubor v úložišti chybí.');
        }

        return $this->disk->get($key) ?? throw new RuntimeException('Soubor v úložišti chybí.');
    }

    public function delete(string $key): void
    {
        if (! $this->disk->delete($key)) {
            throw new RuntimeException('Soubor se nepodařilo smazat.');
        }
    }
}
