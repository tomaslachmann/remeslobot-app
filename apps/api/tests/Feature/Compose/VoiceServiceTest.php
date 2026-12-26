<?php

use Illuminate\Foundation\Console\ServeCommand;
use Tests\Support\Compose\ComposeFile;

it('tajemství výkazu řeči mají jen API a voice, jen z .env, a artisan serve ho pustí do požadavků (#2446)', function () {
    $secrets = array_filter(array_map(fn (array $service) => $service['environment']['VOICE_SPEND_SECRET'] ?? null, ComposeFile::services()));

    expect($secrets)->toBe(['api' => '${VOICE_SPEND_SECRET:-}', 'voice' => '${VOICE_SPEND_SECRET:-}'])
        ->and(ComposeFile::services()['api']['command'])->toStartWith('php artisan serve')
        ->and(ServeCommand::$passthroughVariables)->toContain('VOICE_SPEND_SECRET');
});
