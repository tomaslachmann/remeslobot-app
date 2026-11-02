<?php

use App\Domain\Files\Internal\Storage\LocalObjectStore;
use App\Domain\Files\Internal\Storage\ObjectStore;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Files\MemoryObjectStore;

it('uloží, přečte a smaže obsah na stejném portu', function (string $adapter) {
    if ($adapter === 'disk') {
        $app = new Application(PhpFiles::root());
        $app->instance('config', new Repository);
        $root = sys_get_temp_dir().'/files-'.bin2hex(random_bytes(8));
        $disk = (new FilesystemManager($app))->createLocalDriver(['root' => $root, 'throw' => true]);
        $store = new LocalObjectStore($disk);
    } else {
        $store = new MemoryObjectStore;
    }
    try {
        expect($store)->toBeInstanceOf(ObjectStore::class);
        $store->put('tenant/key', "\0data\xff");
        expect($store->get('tenant/key'))->toBe("\0data\xff");
        $store->delete('tenant/key');
        expect(fn () => $store->get('tenant/key'))->toThrow(Exception::class);
    } finally {
        if (isset($root)) {
            $disk->deleteDirectory('tenant');
            rmdir($root);
        }
    }
})->with(['memory', 'disk']);
