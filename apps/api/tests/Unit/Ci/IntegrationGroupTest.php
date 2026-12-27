<?php

use Tests\Support\Ci\IntegrationGroup;

/*
 * Rozdělení celé sady Integration na runnery nočního běhu (#2555).
 */

it('skupiny dají dohromady každý soubor tests/Integration právě jednou a jsou vyrovnané', function () {
    $root = dirname(__DIR__, 3);
    $groups = array_map(fn (int $group) => IntegrationGroup::files($root, "{$group}/8"), range(1, 8));
    $covered = array_merge(...$groups);
    sort($covered);
    // Výpis složky nezávislý na IntegrationGroup: vynechaná složka nebo soubor tu chybět nebude.
    $existing = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/tests/Integration", FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_ends_with($file->getFilename(), 'Test.php')) {
            $existing[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($existing);

    expect($existing)->not->toBeEmpty()
        ->and($covered)->toBe($existing)
        ->and(max(array_map(count(...), $groups)) - min(array_map(count(...), $groups)))->toBeLessThanOrEqual(1);
});

it('neplatnou skupinu odmítne, aby se část sady potichu nevynechala', function (string $group) {
    expect(fn () => IntegrationGroup::files(dirname(__DIR__, 3), $group))->toThrow(InvalidArgumentException::class);
})->with(['', '0/8', '9/8', '1', '1/0', '1/8x']);
