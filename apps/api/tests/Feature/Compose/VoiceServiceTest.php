<?php

use Illuminate\Foundation\Console\ServeCommand;
use Tests\Support\Compose\ComposeFile;

it('tajemství služby voice mají jen API a voice, jen z .env, a artisan serve je pustí do požadavků (#2446, #255)', function (string $name) {
    $secrets = array_filter(array_map(fn (array $service) => $service['environment'][$name] ?? null, ComposeFile::services()));

    expect($secrets)->toBe(['api' => "\${{$name}:-}", 'voice' => "\${{$name}:-}"])
        ->and(ComposeFile::services()['api']['command'])->toStartWith('php artisan serve')
        ->and(ServeCommand::$passthroughVariables)->toContain($name);
})->with(['VOICE_SPEND_SECRET', 'VOICE_REQUEST_SECRET']);
