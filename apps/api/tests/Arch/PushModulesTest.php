<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Push (#1142): tvar API APNs a FCM je jen v adaptérech a jádro se podle platformy nevětví;
 * nová platforma je nový modul a registrace.
 */

const PUSH_PROVIDER_WORDS = ['apns-', 'thread-id', 'collapse_key', 'messages:send'];

test('tvar API APNs a FCM je jen v adaptérech', function () {
    $violations = [];
    foreach ([...PhpFiles::under('app'), ...PhpFiles::under('config')] as $path => $code) {
        if (str_starts_with($path, 'app/Domain/Push/Gateways/')) {
            continue;
        }
        foreach (PUSH_PROVIDER_WORDS as $word) {
            if (str_contains($code, $word)) {
                $violations[$path][] = $word;
            }
        }
    }

    expect($violations)->toBe([]);
});

test('jádro push se nevětví podle platformy', function () {
    $core = array_filter(PhpFiles::under('app/Domain/Push'), fn (string $code, string $path) => ! str_starts_with($path, 'app/Domain/Push/Gateways/'), ARRAY_FILTER_USE_BOTH);

    expect($core)->not->toBeEmpty();
    foreach ($core as $path => $code) {
        expect(preg_match("/'(ios|android)'|\\bmatch\\s*\\(|Platform::(Ios|Android)/", $code))->toBe(0, "{$path} se nesmí větvit podle platformy.");
    }
});
