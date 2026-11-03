<?php

namespace App\Domain\Files\Internal\Storage;

use RuntimeException;

/** Soukromý lokální disk; zápis je atomický a obsah nikdy neleží v cíli napůl zapsaný. */
final readonly class LocalObjectStore implements ObjectStore
{
    public function __construct(private string $root) {}

    public function put(string $key, mixed $contents): void
    {
        if (! is_resource($contents)) {
            throw new RuntimeException('Obsah souboru musí být stream.');
        }
        $path = $this->path($key);
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Adresář souboru nelze vytvořit.');
        }
        $tmp = $path.'.tmp-'.bin2hex(random_bytes(16));
        $target = fopen($tmp, 'x+b');
        if ($target === false) {
            throw new RuntimeException('Dočasný soubor nelze vytvořit.');
        }
        try {
            if (! chmod($tmp, 0600) || stream_copy_to_stream($contents, $target) === false || ! fflush($target) || ! fsync($target)) {
                throw new RuntimeException('Soubor nelze bezpečně zapsat.');
            }
            fclose($target);
            $target = null;
            if (! rename($tmp, $path)) {
                throw new RuntimeException('Soubor nelze atomicky uložit.');
            }
            // Uloží i nové rodičovské adresáře, nejen zápis v posledním prefixu.
            for ($parent = $directory; ; $parent = dirname($parent)) {
                $this->syncDirectory($parent);
                if ($parent === $this->root) {
                    break;
                }
            }
        } finally {
            if (is_resource($target)) {
                fclose($target);
            }
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public function get(string $key): mixed
    {
        $path = $this->path($key);
        if (! is_file($path) || ($stream = fopen($path, 'rb')) === false) {
            throw new ObjectMissing('Soubor v úložišti chybí.');
        }

        return $stream;
    }

    public function delete(string $key): void
    {
        $path = $this->path($key);
        if (is_file($path) && ! unlink($path)) {
            throw new RuntimeException('Soubor se nepodařilo smazat.');
        }
        $directory = dirname($path);
        if (is_dir($directory)) {
            $this->syncDirectory($directory);
        }
        while ($directory !== $this->root && is_dir($directory) && count(scandir($directory) ?: []) === 2) {
            if (! rmdir($directory)) {
                break;
            }
            $directory = dirname($directory);
        }
    }

    private function path(string $key): string
    {
        StorageKey::assertValid($key);

        return $this->root.'/'.$key;
    }

    private function syncDirectory(string $directory): void
    {
        $dir = fopen($directory, 'r');
        if ($dir === false) {
            throw new RuntimeException('Adresář nelze synchronizovat.');
        }
        try {
            if (! fsync($dir)) {
                throw new RuntimeException('Adresář nelze synchronizovat.');
            }
        } finally {
            fclose($dir);
        }
    }
}
