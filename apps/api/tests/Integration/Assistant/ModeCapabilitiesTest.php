<?php

use App\Domain\Ai\SchemaBudget;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\AppProcess;
use Tests\Support\BoundedProcess;

/*
 * Kontrola schopností modelu a rozpočtu schémat při startu aplikace (#345, návrh §1.7): režim s přemýšlením nebo
 * úsilím, které model z konfigurace neumí, aplikaci nenastartuje. E2e běh 3. 11. 2026 ukázal,
 * že s `AI_MODEL=claude-sonnet-5-5` a režimem bez přemýšlení jinak tiše selže každý tah.
 * Kontrola nepotřebuje klíč ani síť: proces bez `ANTHROPIC_API_KEY` se skutečným ovladačem.
 * Je fail-closed (HTTP, worker, každý příkaz); vynechá jen údržbové příkazy frameworku (review #373 S1).
 */

/**
 * Prostředí se skutečným ovladačem Anthropic bez klíče, modelem `$model` a úsilím `$effort`.
 *
 * @param  array<string, string>  $env  další proměnné (přebijí výchozí)
 * @return array<string, string>
 */
function modelEnv(string $model, string $effort = '', array $env = []): array
{
    return $env + ['AI_DRIVER' => 'anthropic', 'AI_MODEL' => $model, 'AI_EFFORT' => $effort, 'ANTHROPIC_API_KEY' => ''];
}

/**
 * Spustí aplikaci (zavedenou jako příkaz bez jména) s prostředím `$env`, argumenty `$args` a kódem
 * `$beforeBoot` před zavedením ({@see AppProcess::run()}); vrátí, jestli nastartovala, a celý výstup
 * (chybu PHP CLI vypíše na standardní výstup).
 *
 * @param  array<string, string>  $env
 * @param  list<string>  $args
 * @return array{bool, string}
 */
function startWith(array $env, array $args = [], string $beforeBoot = ''): array
{
    $process = AppProcess::run("echo 'nastartováno';", $args, $env, $beforeBoot);
    $output = AppProcess::output($process);

    return [$process->isSuccessful() && $output === 'nastartováno', $output];
}

/** @return array{bool, string} */
function startWithModel(string $model, string $effort = ''): array
{
    return startWith(modelEnv($model, $effort));
}

/**
 * Spustí `php artisan $command` s modelem `$model`; vrátí, jestli doběhl, a celý výstup.
 *
 * @return array{bool, string}
 */
function artisanWithModel(string $command, string $model): array
{
    $process = new BoundedProcess([PHP_BINARY, 'artisan', $command, '--no-interaction'], base_path(), modelEnv($model, env: ['APP_ENV' => 'testing']));
    $process->run();

    return [$process->isSuccessful(), AppProcess::output($process)];
}

/**
 * Pošle HTTP požadavek na `/up` aplikaci zavedené jako webová (ne konzole) s modelem `$model`;
 * vrátí stav odpovědi a chybový výstup (nahlášená výjimka jde do `stderr`).
 *
 * @return array{int, string}
 */
function httpWithModel(string $model): array
{
    $script = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        echo $app->make(Illuminate\Contracts\Http\Kernel::class)->handle(Illuminate\Http\Request::create('/up'))->getStatusCode();
        PHP;
    $env = modelEnv($model, env: ['APP_ENV' => 'testing', 'APP_RUNNING_IN_CONSOLE' => 'false', 'LOG_CHANNEL' => 'stderr']);
    $process = new BoundedProcess([PHP_BINARY, '-r', $script], base_path(), $env);
    $process->run();

    return [(int) $process->getOutput(), $process->getErrorOutput()];
}

/**
 * Zavede aplikaci jako příkaz s modelem `$model`, ve které katalog navíc dostane `$count` nástrojů zákaznického
 * režimu, strict, nebo se `$strict` = `false` nestrict (registrace těsně před startem poskytovatelů); vrátí, jestli
 * nastartovala, a celý výstup.
 *
 * @return array{bool, string}
 */
function startWithStrictTools(int $count, string $model, bool $strict = true): array
{
    $register = <<<'PHP'
        $app->beforeBootstrapping(Illuminate\Foundation\Bootstrap\BootProviders::class, function ($app) {
            foreach (range(1, (int) $_SERVER['argv'][1]) as $i) {
                $app->bind("test.strict.{$i}", fn () => new Tests\Support\Assistant\StrictCatalogTool("strict_".chr(97 + intdiv($i, 26)).chr(97 + $i % 26), strict: $_SERVER['argv'][2] === '1'));
                $app->tag(["test.strict.{$i}"], App\Domain\Assistant\AssistantServiceProvider::TOOLS);
            }
        });

        PHP;

    return startWith(modelEnv($model), [(string) $count, $strict ? '1' : '0'], $register);
}

it('katalog, jehož strict nástroje se do rozpočtu režimu nevejdou, odmítne start aplikace; nestrict nástroj navíc nastartuje', function () {
    [$started, $output] = startWithStrictTools(SchemaBudget::MAX_STRICT_TOOLS + 1, 'claude-haiku-5-5');

    expect($started)->toBeFalse()
        ->and($output)->not->toContain('nastartováno')
        ->and($output)->toContain('Nástroje režimu customer se nevejdou do rozpočtu schémat: ')
        ->and($output)->toContain('strict nástrojů, nejvýš '.SchemaBudget::MAX_STRICT_TOOLS)
        ->and(startWithStrictTools(1, 'claude-haiku-5-5', strict: false))->toBe([true, 'nastartováno']);
});

it('jedno podschéma nad živě ověřený strop odmítne start aplikace (#1073, #1458)', function () {
    $size = app(TurnTools::class)->budget(AssistantMode::Customer)->schemaSize;
    expect($size)->toBeLessThanOrEqual(SchemaBudget::MAX_SCHEMA_SIZE);

    // Testovací strict nástroj bez polí přidá právě jedno podschéma; přidá se jich tolik, aby byl katalog
    // o jedno nad stropem (pod stropem je od #2331, kdy `suggest_other_time` přestal být strict).
    [$started, $output] = startWithStrictTools(SchemaBudget::MAX_SCHEMA_SIZE - $size + 1, 'claude-haiku-5-5');

    expect($started)->toBeFalse()
        ->and($output)->toContain((SchemaBudget::MAX_SCHEMA_SIZE + 1).' velikost strict schémat (odhad: podschémata, hodnoty výčtů a typy), nejvýš '.SchemaBudget::MAX_SCHEMA_SIZE.' (strop zvýšit jen po živém volání zákaznického tahu, zmenšit gramatiku #104)');
});

it('režim bez přemýšlení s modelem, který přemýšlení vypnout neumí, odmítne start aplikace', function () {
    // Tah řemeslníka a zákazníka přemýšlí (adaptive); `off` mají ostatní režimy, třeba dictation.
    [$started, $output] = startWithModel('claude-sonnet-5-5');

    expect($started)->toBeFalse()
        ->and($output)->not->toContain('nastartováno')
        ->and($output)->toContain('Režim dictation: Model `claude-sonnet-5-5` neumí přemýšlení `off`.');
});

it('s výchozím modelem, který režim neumí, radí AI_MODEL i vlastní model režimu', function () {
    [, $output] = startWithModel('claude-sonnet-5-5');

    expect($output)->toContain('Změňte AI_MODEL nebo AI_DICTATION_MODEL nebo AI_EFFORT');
});

it('vlastní model režimu se ověřuje proti přemýšlení toho režimu, ne výchozího modelu', function () {
    // Řemeslník i zákazník přemýšlejí (adaptive): umí to Sonnet i Haiku, takže se režim dá přepnout zpět na Haiku.
    expect(startWith(modelEnv('claude-haiku-5-5', env: ['AI_CUSTOMER_MODEL' => 'claude-sonnet-5-5'])))->toBe([true, 'nastartováno'])
        ->and(startWith(modelEnv('claude-haiku-5-5', env: ['AI_TRADESMAN_MODEL' => 'claude-haiku-5-5', 'AI_CUSTOMER_MODEL' => 'claude-haiku-5-5'])))->toBe([true, 'nastartováno']);

    // Diktát má `off`, který Sonnet neumí.
    [$started, $output] = startWith(modelEnv('claude-haiku-5-5', env: ['AI_DICTATION_MODEL' => 'claude-sonnet-5-5']));

    expect($started)->toBeFalse()
        ->and($output)->toContain('Režim dictation: Model `claude-sonnet-5-5` neumí přemýšlení `off`. Změňte AI_DICTATION_MODEL nebo AI_EFFORT');
});

it('vlastní model režimu, který aplikace nezná (překlep), odmítne start s radou opravit jeho proměnnou', function () {
    [$started, $output] = startWith(modelEnv('claude-haiku-5-5', env: ['AI_CUSTOMER_MODEL' => 'claude-sonet-5-5']));

    expect($started)->toBeFalse()
        ->and($output)->toContain('Režim customer: Model `claude-sonet-5-5` z AI_CUSTOMER_MODEL aplikace nezná (není v ceníku `ai.prices`). Změňte AI_CUSTOMER_MODEL nebo AI_EFFORT');
});

it('nastavení věty o změnách, které její model neumí, odmítne start aplikace', function () {
    [$started, $output] = startWith(modelEnv('claude-haiku-5-5', env: ['AI_CHANGE_SENTENCE_MODEL' => 'claude-sonnet-5-5', 'AI_CHANGE_SENTENCE_THINKING' => 'off']));

    expect($started)->toBeFalse()
        ->and($output)->toContain('Věta o změnách: Model `claude-sonnet-5-5` neumí přemýšlení `off`.')
        ->and($output)->toContain('AI_CHANGE_SENTENCE_THINKING');
});

it('nastavení karantény, které její model neumí, odmítne start aplikace s radou opravit AI_QUARANTINE_*', function () {
    [$started, $output] = startWith(modelEnv('claude-haiku-5-5', env: ['AI_QUARANTINE_MODEL' => 'claude-sonnet-5-5', 'AI_QUARANTINE_THINKING' => 'off']));

    expect($started)->toBeFalse()
        ->and($output)->toContain('Karanténa: Model `claude-sonnet-5-5` neumí přemýšlení `off`.')
        ->and($output)->toContain('AI_QUARANTINE_THINKING');
});

it('neznámé úsilí z konfigurace odmítne start jako chyba konfigurace; platné, které režim přebije vlastním, start nezastaví', function () {
    // Zákaznický režim má vlastní úsilí `low`, výchozí `max` z konfigurace se ho netýká.
    [$unknown, $output] = startWithModel('claude-haiku-5-5', 'nejvic');

    expect($unknown)->toBeFalse()
        ->and($output)->toContain('Chybná konfigurace modelu: Neznámé úsilí modelu `nejvic` (AI_EFFORT).')
        ->and($output)->not->toContain('Režim ')
        ->and(startWithModel('claude-haiku-5-5', 'max'))->toBe([true, 'nastartováno']);
});

it('neznámý ovladač odmítne start s radou opravit AI_DRIVER, ne model ani režim', function () {
    [$started, $output] = startWith(modelEnv('claude-haiku-5-5', env: ['AI_DRIVER' => 'nope']));

    expect($started)->toBeFalse()
        ->and($output)->toContain('Chybná konfigurace modelu: Neznámý ovladač modelu `nope` (AI_DRIVER).')
        ->and($output)->not->toContain('Režim ')
        ->and($output)->not->toContain('AI_MODEL');
});

it('model, který nastavení všech režimů umí, aplikace nastartuje i bez klíče (klíč selže až ve volání)', function () {
    expect(startWithModel('eu.anthropic.claude-haiku-5-5'))->toBe([true, 'nastartováno']);
});

it('kontrola se ptá jen na ID modelu: chybný disk obrázků start nezastaví, selže až ve volání', function () {
    expect(startWith(modelEnv('claude-haiku-5-5', env: ['AI_IMAGES_DISK' => 'neexistuje'])))->toBe([true, 'nastartováno']);
});

it('údržbový příkaz frameworku (composer install, výpis příkazů) doběhne i s modelem, který režimy neumí', function (string $command) {
    [$ran, $output] = artisanWithModel($command, 'claude-sonnet-5-5');

    expect($ran)->toBeTrue($output)
        ->and($output)->not->toContain('neumí přemýšlení');
})->with(['package:discover', 'list', 'route:list', 'event:list']);

it('jiný příkaz s modelem, který režimy neumí, nastartovat nejde', function () {
    [$ran, $output] = artisanWithModel('about', 'claude-sonnet-5-5');

    expect($ran)->toBeFalse()
        ->and($output)->toContain('Režim dictation: Model `claude-sonnet-5-5` neumí přemýšlení `off`.');
});

it('HTTP požadavek s modelem, který režimy neumí, skončí chybou; s modelem, který je umí, projde', function () {
    [$status, $errors] = httpWithModel('claude-sonnet-5-5');

    expect($status)->toBe(500)
        ->and($errors)->toContain('Režim dictation: Model `claude-sonnet-5-5` neumí přemýšlení `off`.')
        ->and(httpWithModel('claude-haiku-5-5')[0])->toBe(200);
});
