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

// Kdo se řemeslníka týká, rozhodují dohody při založení návrhu (#2539); vlastní cesta na telefon by je obešla.
// Hlídá se každé použití třídy, ne tvar volání: nový uživatel sem patří jen s důvodem.
test('na telefon posílá jen push o návrzích, bezpečnost účtu a tichá další zastávka', function () {
    $users = array_keys(array_filter(
        array_map(fn (string $code): string => (string) preg_replace('/^use [^;]+;$/m', '', PhpFiles::withoutComments($code)), PhpFiles::under('app')),
        fn (string $code): bool => preg_match('/\bPushDevices\b/', $code) === 1,
    ));

    expect($users)->toEqualCanonicalizing([
        'app/Domain/Push/PushDevices.php',
        'app/Domain/Push/SendPush.php',
        // Obsah další zastávky v telefonu, bez oznámení.
        'app/Domain/Push/NextStop/SyncNextStops.php',
        'app/Domain/Users/Devices/AnnounceNewDevice.php',
    ]);
});

test('jak se řemeslník o návrhu dozví, rozhoduje jen založení návrhu', function () {
    $deciders = array_keys(array_filter(PhpFiles::under('app'), fn (string $code): bool => preg_match('/\bInformTradesman\b(?=::class\)|\s+\$)/', $code) === 1));

    expect($deciders)->toBe(['app/Domain/Proposals/Actions/RaiseProposal.php']);
});
