<?php

use Tests\Support\Ci\IntegrationGroup;

/*
 * Rozdělení celé sady Integration na runnery nočního běhu (#2555).
 */

it('skupiny se nepřekrývají, jsou vyrovnané a dají dohromady celou sadu', function () {
    $root = dirname(__DIR__, 3);
    $groups = array_map(fn (int $group) => IntegrationGroup::files($root, "{$group}/8"), range(1, 8));
    $all = array_merge(...$groups);
    sort($all);
    $whole = IntegrationGroup::files($root, '1/1');
    sort($whole);

    expect($all)->toBe($whole)
        ->and($whole)->toContain('tests/Integration/Actions/OwnerLockTest.php')
        ->and(max(array_map(count(...), $groups)) - min(array_map(count(...), $groups)))->toBeLessThanOrEqual(1);
});

it('neplatnou skupinu odmítne, aby se část sady potichu nevynechala', function (string $group) {
    expect(fn () => IntegrationGroup::files(dirname(__DIR__, 3), $group))->toThrow(InvalidArgumentException::class);
})->with(['', '0/8', '9/8', '1', '1/0', '1/8x']);
