<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;

uses(CleanDatabase::class);

/** Začátek hovoru v samostatném procesu; vypíše odpověď. */
const OPEN_CALL = <<<'PHP'
    DB::statement("set application_name = 'open-call'");
    config(['vonage.assistant_number' => ['number' => '+420910123456', 'company_id' => $argv[1]]]);
    echo json_encode(app(App\Domain\PhoneCalls\PhoneCalls::class)->open('hovor-1', '+420910123456', '+420777123456', Carbon\CarbonImmutable::parse('2026-11-19T13:00:00Z')));
    PHP;

// Klient po 2,5 s spojení zavře a pošle totéž znovu, zatímco první požadavek ještě běží.
it('souběžné začátky téhož hovoru dostanou tutéž odpověď a vznikne jeden hovor, člověk i místnost', function (string $table) {
    $company = Companies::create('Hájek podlahy');
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    // Čtení projde, zápis čeká: oba požadavky hovor hledaly dřív, než ho některý založil.
    $owner->statement("lock table {$table} in share row exclusive mode");
    $processes = [AppProcess::start(OPEN_CALL, [$company->id]), AppProcess::start(OPEN_CALL, [$company->id])];
    try {
        AppProcess::waitUntilBlocked('open-call', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    $answers = array_map(function (Process $process) {
        $process->wait();

        return trim(AppProcess::output($process));
    }, $processes);

    expect($answers)->toBe(['{"answer":false}', '{"answer":false}'])
        ->and(People::count($company, 'phone_calls'))->toBe(1)
        ->and(People::count($company))->toBe(1)
        ->and(People::count($company, 'rooms'))->toBe(1);
})->with(['zápis hovoru' => 'phone_calls', 'založení člověka' => 'persons', 'založení místnosti' => 'rooms']);
