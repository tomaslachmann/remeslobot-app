<?php

namespace Tests\Support\Files;

use App\Domain\Files\FilesServiceProvider;
use App\Domain\Files\Internal\Storage\ObjectMissing;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Retention\RetentionClasses;
use RuntimeException;
use Tests\Support\Files\Retention\TestRetention;

final class FileFixtures
{
    public static function bindRetention(): void
    {
        app()->tag([TestRetention::class], FilesServiceProvider::RETENTION_CLASSES);
        app()->forgetInstance(RetentionClasses::class);
    }

    /** Binární PNG; jiná data lze připojit pro testy unikátních obsahů. */
    public static function png(string $suffix = ''): string
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l6kAAAAASUVORK5CYII=', true);

        return is_string($png) ? $png.$suffix : throw new RuntimeException('Neplatná fixture.');
    }

    /** @return resource */
    public static function stream(string $bytes): mixed
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Nelze vytvořit stream.');
        }
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /** @param resource $stream */
    public static function contents(mixed $stream): string
    {
        try {
            $bytes = stream_get_contents($stream);

            return $bytes !== false ? $bytes : throw new RuntimeException('Stream nelze číst.');
        } finally {
            fclose($stream);
        }
    }

    /** Leží obsah s klíčem `$key` v úložišti? */
    public static function stored(string $key): bool
    {
        try {
            fclose(app(ObjectStore::class)->get($key));

            return true;
        } catch (ObjectMissing) {
            return false;
        }
    }
}
