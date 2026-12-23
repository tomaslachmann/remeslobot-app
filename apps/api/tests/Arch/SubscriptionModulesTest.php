<?php

use Tests\Support\Arch\RegistryModules;

/*
 * Tarify, období, režimy plateb a poskytovatelé plateb jsou moduly v registrech (CLAUDE.md: varianty jako moduly). Jádro
 * předplatného nezná jejich jména ani třídy; moduly zná jen service provider.
 */
const SUBSCRIPTIONS_DIR = 'app/Domain/Subscriptions';

const SUBSCRIPTIONS_REGISTRIES = ['Plans', 'Periods', 'Payments', 'Gateways'];

test('jádro předplatného nezná jména tarifů, období ani režimů plateb', function () {
    $names = RegistryModules::names(SUBSCRIPTIONS_DIR, SUBSCRIPTIONS_REGISTRIES);

    expect($names)->toContain('assistant', 'month', 'year', 'pilot', 'live', 'fake')
        ->and(RegistryModules::literalsInCore(SUBSCRIPTIONS_DIR, SUBSCRIPTIONS_REGISTRIES, $names))->toBe([]);
});

/*
 * Zvenku modul předplatného jeho tarify, období ani režimy plateb nezná: výchozí předplatné nové firmy dává
 * jediný vstup `StartSubscription::forNewCompany()`.
 */
$subscriptionModules = [];

foreach (SUBSCRIPTIONS_REGISTRIES as $registry) {
    foreach (glob(__DIR__.'/../../'.SUBSCRIPTIONS_DIR."/{$registry}/*", GLOB_ONLYDIR) ?: [] as $dir) {
        $subscriptionModules[] = "App\\Domain\\Subscriptions\\{$registry}\\".basename($dir);
    }
}

test('modul předplatného má tarify, období a režimy plateb jako moduly', function () use ($subscriptionModules) {
    expect($subscriptionModules)->toContain('App\Domain\Subscriptions\Plans\Assistant', 'App\Domain\Subscriptions\Periods\Month');
});

foreach ($subscriptionModules as $module) {
    arch("{$module} používá jen modul předplatného")
        ->expect($module)
        ->toOnlyBeUsedIn(['App\Domain\Subscriptions', 'Tests']);
}
