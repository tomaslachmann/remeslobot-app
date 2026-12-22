<?php

use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Internal\Storage\StorageKey;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Files\VanishingDirectory;

it('uloží, přečte a smaže obsah na stejném portu', function (string $adapter) {
    $root = sys_get_temp_dir().'/files-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $store = $adapter === 'disk' ? new LocalObjectStore($root) : new MemoryObjectStore;
    $key = StorageKey::for('01900000-0000-7000-8000-000000000001', hash('sha256', "\0data\xff"));
    try {
        expect($store)->toBeInstanceOf(ObjectStore::class);
        $input = FileFixtures::stream("\0data\xff");
        $store->put($key, $input);
        fclose($input);
        expect(FileFixtures::contents($store->get($key)))->toBe("\0data\xff");
        if ($adapter === 'disk') {
            expect(fileperms($root.'/'.$key) & 0777)->toBe(0600);
        }
        $store->delete($key);
        $store->delete($key);
        expect(fn () => $store->get($key))->toThrow(RuntimeException::class, 'chybí');
    } finally {
        if ($adapter === 'disk') {
            $path = dirname($root.'/'.$key);
            while ($path !== $root) {
                rmdir($path);
                $path = dirname($path);
            }
        }
        rmdir($root);
    }
})->with(['memory', 'disk']);

it('úklid přeskočí adresář, který během průchodu někdo smazal, a pokračuje', function () {
    stream_wrapper_register('vanishing', VanishingDirectory::class);
    try {
        expect((new LocalObjectStore('vanishing://root'))->cleanupTemporaryFiles(time()))->toBe(0)
            ->and(VanishingDirectory::$opened)->toBe(['vanishing://root', 'vanishing://root/export.build']);
    } finally {
        stream_wrapper_unregister('vanishing');
    }
});

it('uklidí pouze staré nezamčené dočasné soubory', function () {
    $root = sys_get_temp_dir().'/files-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $old = $root.'/'.str_repeat('a', 64).'.tmp-'.str_repeat('b', 32);
    $locked = $root.'/'.str_repeat('c', 64).'.tmp-'.str_repeat('d', 32);
    $fresh = $root.'/'.str_repeat('e', 64).'.tmp-'.str_repeat('f', 32);
    file_put_contents($old, 'old');
    file_put_contents($locked, 'active');
    file_put_contents($fresh, 'fresh');
    touch($old, time() - 172800);
    touch($locked, time() - 172800);
    $handle = fopen($locked, 'r+b');
    flock($handle, LOCK_EX);
    try {
        expect((new LocalObjectStore($root))->cleanupTemporaryFiles(time() - 86400))->toBe(1)
            ->and(file_exists($old))->toBeFalse()->and(file_exists($locked))->toBeTrue()->and(file_exists($fresh))->toBeTrue();
    } finally {
        fclose($handle);
        unlink($locked);
        unlink($fresh);
        rmdir($root);
    }
});
