<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Tarify a období platby jsou moduly v registrech (CLAUDE.md: varianty jako moduly). Jádro
 * předplatného nezná jejich jména ani třídy; moduly zná jen service provider.
 */
const SUBSCRIPTIONS_DIR = 'app/Domain/Subscriptions';

const SUBSCRIPTIONS_REGISTRIES = ['Plans', 'Periods'];

test('jádro předplatného nezná jména tarifů ani období platby', function () {
    $names = RegistryModules::names(SUBSCRIPTIONS_DIR, SUBSCRIPTIONS_REGISTRIES);

    expect($names)->toContain('assistant', 'month', 'year')
        ->and(RegistryModules::literalsInCore(SUBSCRIPTIONS_DIR, SUBSCRIPTIONS_REGISTRIES, $names))->toBe([]);
});

test('jádro předplatného neodkazuje na třídy tarifů a období, jen na rozhraní a registr', function () {
    expect(RegistryModules::moduleClassesInCore(SUBSCRIPTIONS_DIR, SUBSCRIPTIONS_REGISTRIES, ['SubscriptionsServiceProvider.php']))->toBe([]);
});
