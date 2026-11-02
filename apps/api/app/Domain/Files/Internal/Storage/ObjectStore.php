<?php

namespace App\Domain\Files\Internal\Storage;

/** Fyzické objekty; přístup k nim řídí modul souborů, nikdy volající podle klíče. */
interface ObjectStore
{
    public function put(string $key, string $contents): void;

    public function get(string $key): string;

    public function delete(string $key): void;
}
