<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Actions\InsertRow;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Zařazení a převzetí čtou okno zpráv pod sdíleným zámkem nastavení (review #186, kolo 6, L-2).
 * Změna nastavení, která drží výhradní zámek (třeba „smí“ u připomínek o víkendu), tak
 * nepřehlédne zprávu zdrženou souběžně podle starého nastavení: zpráva počká na commit změny a
 * okno spočítá už s novým nastavením. Test drží výhradní zámek spojením vlastníka, mezitím
 * nastavení změní a teprve pak zámek pustí. 6. 11. 2026 je pátek, 7. 11. sobota.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * Pustí `$script` v procesu, počká, až čeká na zámek nastavení firmy, mezitím řemeslníkovo
 * „smí“ zapíše přímo do nastavení a zámek pustí; vrátí skončený proces.
 *
 * @param  list<string>  $args
 */
function whileSettingsChange(Company $company, string $script, array $args): Process
{
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('outbound_settings', $company->id);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start($script, $args);
        AppProcess::waitUntilBlocked('outbound_settings_lock_test', 1, [$process]);
        $owner->table('outbound_settings')->where('company_id', $company->id)->update(['weekend_reminders' => true]);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

    return $process;
}

function lockTestCompany(): Company
{
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);
    // Okno je dohoda (#260), řádek nastavení s privilegii, které test souběžně mění, firma dostane zvlášť.
    CompanyActions::run($a, new InsertRow('outbound_settings', ['id' => (string) Str::uuid7(), 'company_id' => $a->id]));

    return $a;
}

it('zařazení počká na změnu nastavení: připomínka v sobotu po souběžném „smí“ nezůstane zdržená', function () {
    $a = lockTestCompany();
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');

    $process = whileSettingsChange($a, <<<'PHP'
        Tests\Support\Outbound::at('2026-11-07 10:00');
        Illuminate\Support\Facades\DB::statement("set application_name = 'outbound_settings_lock_test'");
        $result = app(App\Domain\Rooms\Outbound\CustomerOutbox::class)->send(
            App\Domain\Actions\Actor::assistant($argv[1]), $argv[2], Tests\Support\Outbound::appointmentReminder('2026-11-07 12:00'),
            App\Domain\Rooms\InitiatedBy::Assistant, 'test:settings-lock', null,
        );
        echo json_encode($result->data);
        PHP, [$a->id, $customer['room']]);
    $queued = json_decode(trim($process->getOutput()), true);

    expect($queued['held_until'])->toBeNull()
        ->and(Outbound::message($a, $queued['message_id'])->held_until)->toBeNull();
});

it('převzetí počká na změnu nastavení: zpráva zdržená až při převzetí v pátek po 18:00 čeká jen do soboty 8:00', function () {
    $a = lockTestCompany();
    Outbound::at('2026-11-06 17:59:30');
    $customer = Outbound::customer($a, 'sms');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-07 12:00'), InitiatedBy::Assistant));

    whileSettingsChange($a, <<<'PHP'
        Tests\Support\Outbound::at('2026-11-06 18:01');
        Illuminate\Support\Facades\DB::statement("set application_name = 'outbound_settings_lock_test'");
        app(App\Domain\Rooms\Outbound\Dispatch\Dispatcher::class)->dispatchQueued($argv[1], $argv[2]);
        PHP, [$a->id, $message->id]);

    expect(Outbound::zulu(Outbound::message($a, $message->id)->held_until))->toBe('2026-11-07 07:00');
});

it('přiřazení počká na uvolňování zpráv před zamčením místnosti', function () {
    $company = lockTestCompany();
    $hidden = Rooms::hiddenCall($company, null);
    $person = People::create($company, 'Jana', '+420731000111');
    $owner = DB::connection(Connections::OWNER);
    $settingsKey = TransactionLock::key('outbound_settings', $company->id);
    $roomKey = TransactionLock::key('room', "{$company->id}:room:{$hidden->roomId}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$settingsKey]);
    $process = AppProcess::start(<<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'assignment_settings_order'");
        $action = new App\Domain\Rooms\Actions\AssignRoom($argv[2], $argv[3]);
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), $action);
        echo $result->outcome->value;
        CODE, [$company->id, $hidden->roomId, $person]);
    try {
        AppProcess::waitUntilBlocked('assignment_settings_order', 1, [$process]);
        $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$roomKey]);
        if ($free) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$roomKey]);
        }
        expect($free)->toBeTrue();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$settingsKey]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe('ok');
});
