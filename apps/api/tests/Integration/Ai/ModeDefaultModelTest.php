<?php

/*
 * Výchozí model tahu v režimu (rozhodnutí zakladatele 3. 12. 2026 u zákazníka a 5. 12. 2026 u řemeslníka):
 * u ovladače Anthropic jede tah řemeslníka a zákazníka na Sonnetu 5.5, ostatní režimy na `ai.model`.
 * ID modelu patří poskytovateli, proto jiný ovladač dostane `null` (= `ai.model`). Konfigurace se čte
 * znovu, protože záleží na `AI_DRIVER` a `AI_<REŽIM>_MODEL` při načtení.
 */

/**
 * Model každého režimu z `config/ai.php` načteného s ovladačem `$driver` a proměnnými `$env`.
 *
 * @param  array<string, string>  $env
 * @return array<string, ?string>
 */
function modeModelsFor(string $driver, array $env = []): array
{
    $names = ['AI_DRIVER', 'AI_TRADESMAN_MODEL', 'AI_CUSTOMER_MODEL', 'AI_PHONE_MODEL', 'AI_WATCHER_MODEL', 'AI_DICTATION_MODEL', 'AI_DRAWER_SEARCH_MODEL'];
    $saved = array_intersect_key($_SERVER, array_flip($names));
    foreach ($names as $name) {
        $_SERVER[$name] = '';
    }
    foreach (['AI_DRIVER' => $driver] + $env as $name => $value) {
        $_SERVER[$name] = $value;
    }

    try {
        return array_map(fn (array $mode) => $mode['model'], (require config_path('ai.php'))['modes']);
    } finally {
        foreach ($names as $name) {
            unset($_SERVER[$name]);
        }
        $_SERVER += $saved;
    }
}

it('s Anthropicem jede tah řemeslníka a zákazníka ve výchozím stavu na Sonnetu, ostatní režimy na `ai.model`', function () {
    expect(modeModelsFor('anthropic'))->toBe([
        'tradesman' => 'claude-sonnet-5-5',
        'customer' => 'claude-sonnet-5-5',
        'phone' => null,
        'watcher' => null,
        'dictation' => null,
        'drawer_search' => null,
    ]);
});

it('proměnná režimu výchozí model přebije, ostatní režimy zůstanou', function () {
    $models = modeModelsFor('anthropic', ['AI_TRADESMAN_MODEL' => 'claude-haiku-5-5', 'AI_WATCHER_MODEL' => 'claude-opus-5-5']);

    expect($models)->toMatchArray(['tradesman' => 'claude-haiku-5-5', 'customer' => 'claude-sonnet-5-5', 'watcher' => 'claude-opus-5-5']);
});

it('ovladač bez Sonnetu nedostane ID Anthropicu: tah jede na `ai.model`', function (string $driver) {
    expect(modeModelsFor($driver))->each->toBeNull();
})->with(['mistral', 'azure', 'fake']);

it('testovací konfigurace nenese vlastní model režimu, tahy v testech jedou na `ai.model`', function () {
    expect(config('ai.modes'))->each->toBe(['model' => null]);
});
