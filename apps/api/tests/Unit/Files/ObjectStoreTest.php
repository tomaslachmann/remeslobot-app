<?php

use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Files\Internal\Storage\StorageKey;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;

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
        rmdir($root);
    }
})->with(['memory', 'disk']);
