<?php

use App\Domain\Files\Internal\Storage\ObjectStore;

it('odmítne chybějící, kořenovou nebo veřejnou cestu k souborům', function (?string $root) {
    config(['files.root' => $root]);
    app()->forgetInstance(ObjectStore::class);
    expect(fn () => app(ObjectStore::class))->toThrow(LogicException::class);
})->with([
    'chybí' => null,
    'kořen disku' => '/',
    'veřejný adresář' => fn () => public_path(),
]);

it('testy nepoužívají perzistentní úložiště aplikace', function () {
    expect(config('files.root'))->toBe('/tmp/remeslobot-test-files');
});
