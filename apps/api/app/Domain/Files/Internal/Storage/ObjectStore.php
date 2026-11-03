<?php

namespace App\Domain\Files\Internal\Storage;

/** Fyzické objekty; přístup k nim řídí modul souborů, nikdy volající podle klíče. */
interface ObjectStore
{
    /** @param resource $contents */
    public function put(string $key, mixed $contents): void;

    /** @return resource */
    public function get(string $key): mixed;

    public function delete(string $key): void;

    public function cleanupTemporaryFiles(int $olderThan, int $limit = 500): int;
}
