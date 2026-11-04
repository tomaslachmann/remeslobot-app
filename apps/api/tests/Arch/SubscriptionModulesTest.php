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

/*
 * Zvenku modul předplatného jeho tarify a období nezná: výchozí předplatné nové firmy dává
 * jediný vstup `StartSubscription::forNewCompany()`.
 */
$subscriptionModules = [];

foreach (SUBSCRIPTIONS_REGISTRIES as $registry) {
    foreach (glob(__DIR__.'/../../'.SUBSCRIPTIONS_DIR."/{$registry}/*", GLOB_ONLYDIR) ?: [] as $dir) {
        $subscriptionModules[] = "App\\Domain\\Subscriptions\\{$registry}\\".basename($dir);
    }
}

test('modul předplatného má tarify i období platby jako moduly', function () use ($subscriptionModules) {
    expect($subscriptionModules)->toContain('App\Domain\Subscriptions\Plans\Assistant', 'App\Domain\Subscriptions\Periods\Month');
});

foreach ($subscriptionModules as $module) {
    arch("{$module} používá jen modul předplatného")
        ->expect($module)
        ->toOnlyBeUsedIn(['App\Domain\Subscriptions', 'Tests']);
}
