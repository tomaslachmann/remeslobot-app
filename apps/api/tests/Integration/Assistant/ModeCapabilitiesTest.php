<?php

use Tests\Support\AppProcess;

/*
 * Kontrola schopností modelu při startu aplikace (#345, návrh §1.7): režim s přemýšlením nebo
 * úsilím, které model z konfigurace neumí, aplikaci nenastartuje. E2e běh 3. 11. 2026 ukázal,
 * že s `AI_MODEL=claude-sonnet-5-5` a režimem bez přemýšlení jinak tiše selže každý tah.
 * Kontrola nepotřebuje klíč ani síť: proces bez `ANTHROPIC_API_KEY` se skutečným ovladačem.
 */

/**
 * Spustí aplikaci se skutečným ovladačem Anthropic, modelem `$model` a úsilím `$effort`; vrátí,
 * jestli nastartovala, a celý výstup (chybu PHP CLI vypíše na standardní výstup).
 *
 * @return array{bool, string}
 */
function startWithModel(string $model, string $effort = ''): array
{
    $process = AppProcess::run("echo 'nastartováno';", env: ['AI_DRIVER' => 'anthropic', 'AI_MODEL' => $model, 'AI_EFFORT' => $effort, 'ANTHROPIC_API_KEY' => '']);
    $output = $process->getOutput().$process->getErrorOutput();

    return [$process->isSuccessful() && $output === 'nastartováno', $output];
}

it('režim bez přemýšlení s modelem, který přemýšlení vypnout neumí, odmítne start aplikace', function () {
    [$started, $output] = startWithModel('claude-sonnet-5-5');

    expect($started)->toBeFalse()
        ->and($output)->not->toContain('nastartováno')
        ->and($output)->toContain('Režim customer: Model `claude-sonnet-5-5` neumí přemýšlení `off`.');
});

it('neznámé úsilí z konfigurace odmítne start; platné, které režim přebije vlastním, start nezastaví', function () {
    // Zákaznický režim má vlastní úsilí `low`, výchozí `max` z konfigurace se ho netýká.
    [$unknown, $output] = startWithModel('claude-haiku-5-5', 'nejvic');

    expect($unknown)->toBeFalse()
        ->and($output)->toContain('Režim customer: Neznámé úsilí modelu `nejvic` (AI_EFFORT).')
        ->and(startWithModel('claude-haiku-5-5', 'max'))->toBe([true, 'nastartováno']);
});

it('model, který nastavení všech režimů umí, aplikace nastartuje i bez klíče (klíč selže až ve volání)', function () {
    expect(startWithModel('eu.anthropic.claude-haiku-5-5'))->toBe([true, 'nastartováno']);
});
