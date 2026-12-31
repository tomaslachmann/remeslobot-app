<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Zařazení a převzetí čtou okno zpráv pod sdíleným zámkem nastavení (review #186, kolo 6, L-2).
 * Změna nastavení, která drží výhradní zámek (třeba „smí“ u připomínek o víkendu), tak
 * nepřehlédne zprávu zdrženou souběžně podle starého nastavení: zpráva počká na commit změny a
 * okno spočítá už s novým nastavením. Test drží výhradní zámek spojením vlastníka, mezitím
 * nastavení změní a teprve pak zámek pustí. 6. 11. 2026 je pátek, 7. 11. sobota.
 *
 * Opačná strana (#260 část a2, review #1302 L5): změna okna je dohoda a každý její zápis, akcí okna i přímou
 * dohodou, počká na zámek nastavení dřív, než vezme zámek rozsahu dohody. Zámek je výhradní: zařazení zprávy pod
 * sdíleným zámkem počká, dokud rozepsaná dohoda o okně nedoběhne (mutace kola 2 review #1302).
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/**
 * Pustí `$script` v procesu, počká, až čeká na zámek nastavení firmy, mezitím řemeslníkovo
 * „smí“ zapíše jako dohodu a zámek pustí; vrátí skončený proces.
 *
 * @param  list<string>  $args
 */
function whileSettingsChange(Company $company, string $script, array $args): Process
{
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('outbound_settings', $company->id);
    $rule = Rules::identity($company);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    try {
        $process = AppProcess::start($script, $args);
        AppProcess::waitUntilBlocked('outbound_settings_lock_test', 1, [$process]);
        $owner->table('rule_versions')->insert([
            ...Rules::row($company, $rule, 'weekend_reminders', 'Připomínky termínů zákazníkům smí chodit i o víkendu.', '[2026-11-01 00:00+00,)'),
            'params' => json_encode(['allowed' => true], JSON_THROW_ON_ERROR),
        ]);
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
            App\Domain\Rooms\InitiatedBy::Assistant, null, 'test:settings-lock', null,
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

/**
 * Pustí zápis dohody druhu `$kind` (`$script`) v procesu, zatímco test drží zámek nastavení firmy: proces na něj musí čekat
 * a zámek rozsahu dohody nesmí mít (sonda `pg_try_advisory_lock`). Po puštění zámku zápis doběhne.
 */
function agreementWaitsForSettings(Company $company, string $kind, string $script): void
{
    $owner = DB::connection(Connections::OWNER);
    $settingsKey = TransactionLock::key('outbound_settings', $company->id);
    $scopeKey = TransactionLock::key('rule_scope', "{$company->id}:{$kind}:company:{$company->id}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$settingsKey]);
    $process = AppProcess::start($script, [$company->id, (string) Str::uuid7()]);
    try {
        AppProcess::waitUntilBlocked('window_settings_order', 1, [$process]);
        $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$scopeKey]);
        if ($free) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$scopeKey]);
        }
        expect($free)->toBeTrue();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$settingsKey]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe('ok');
}

/** Totéž pro zápis okna Po 9–12. */
function windowWaitsForSettings(Company $company, string $script): void
{
    agreementWaitsForSettings($company, 'initiation_window', $script);
    expect(CompanyContext::run($company->id, fn () => InitiationWindow::of($company)->toArray()))->toBe([1 => [['09:00', '12:00']]]);
}

it('dohoda o připomínkách o víkendu počká na zámek nastavení dřív, než vezme zámek dohody', function () {
    $a = Companies::create('Hájek podlahy');

    agreementWaitsForSettings($a, 'weekend_reminders', <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'window_settings_order'");
        $action = new App\Domain\Rules\Actions\AgreeRule('weekend_reminders', 'company', null, '', 'proposal', ['allowed' => true]);
        echo app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action)->outcome->value;
        CODE);

    expect(Rules::count($a))->toBe(1);
});

it('změna okna počká na zámek nastavení dřív, než vezme zámek dohody', function () {
    windowWaitsForSettings(Companies::create('Hájek podlahy'), <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'window_settings_order'");
        $action = new App\Domain\Rooms\Outbound\Settings\SetInitiationWindow([1 => [['09:00', '12:00']]]);
        echo app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action)->outcome->value;
        CODE);
});

it('přímá dohoda o okně počká na zámek nastavení stejně jako akce okna', function () {
    windowWaitsForSettings(Companies::create('Hájek podlahy'), <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'window_settings_order'");
        $action = new App\Domain\Rules\Actions\AgreeRule('initiation_window', 'company', null, 'Piš do 12.', 'sentence', ['week' => [1 => [['09:00', '12:00']]]]);
        echo app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action)->outcome->value;
        CODE);
});

it('změna okna čte platné okno až pod zámkem: souběžně nahrazené okno nahradí znovu, neodmítne se', function () {
    $a = Companies::create('Hájek podlahy');
    $first = Rules::id(Outbound::window($a, [1 => [['08:00', '18:00']]]));
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('outbound_settings', $a->id);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $process = AppProcess::start(<<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'window_settings_order'");
        $action = new App\Domain\Rooms\Outbound\Settings\SetInitiationWindow([1 => [['09:00', '12:00']]]);
        echo app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action)->outcome->value;
        CODE, [$a->id, (string) Str::uuid7()]);
    try {
        AppProcess::waitUntilBlocked('window_settings_order', 1, [$process]);
        // Mezitím okno změní jiný zápis: platná verze se nahradí, jako by ji nahradila dohoda.
        $at = $owner->scalar('select clock_timestamp()');
        $owner->update("update rule_versions set valid_during = tstzrange(lower(valid_during), ?, '[)') where id = ?", [$at, $first]);
        $owner->table('rule_versions')->insert([
            ...Rules::row($a, $owner->table('rule_versions')->where('id', $first)->value('rule_id'), 'initiation_window', 'Zákazníkům sama piš jen út 10:00–11:00; jindy ne.', "[{$at},)"),
            'params' => json_encode(['week' => [2 => [['10:00', '11:00']]]], JSON_THROW_ON_ERROR),
            'supersedes_id' => $first,
        ]);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    $process->wait();

    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
        ->and(trim($process->getOutput()))->toBe('ok')
        ->and(CompanyContext::run($a->id, fn () => InitiationWindow::of($a)->toArray()))->toBe([1 => [['09:00', '12:00']]]);
});

it('čtenář čeká na zápis přímé dohody, kterou okno čte: zařazení zprávy ji nečte vedle rozepsané změny', function (string $kind, array $params) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-07 10:00');
    $customer = Outbound::customer($a, 'sms');
    $owner = DB::connection(Connections::OWNER);
    // Zápis dohody se zastaví na zámku rozsahu, výhradní zámek nastavení už drží.
    $scopeKey = TransactionLock::key('rule_scope', "{$a->id}:{$kind}:company:{$a->id}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$scopeKey]);
    try {
        $writer = AppProcess::start(<<<'CODE'
            Illuminate\Support\Facades\DB::statement("set application_name = 'window_writer'");
            $action = new App\Domain\Rules\Actions\AgreeRule($argv[3], 'company', null, '', 'sentence', json_decode($argv[4], true));
            echo app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), $action)->outcome->value;
            CODE, [$a->id, (string) Str::uuid7(), $kind, json_encode($params, JSON_THROW_ON_ERROR)]);
        AppProcess::waitUntilBlocked('window_writer', 1, [$writer]);
        $reader = AppProcess::start(<<<'PHP'
            Tests\Support\Outbound::at('2026-11-07 10:00');
            Illuminate\Support\Facades\DB::statement("set application_name = 'window_reader'");
            app(App\Domain\Rooms\Outbound\CustomerOutbox::class)->send(
                App\Domain\Actions\Actor::assistant($argv[1]), $argv[2], Tests\Support\Outbound::appointmentReminder('2026-11-07 12:00'),
                App\Domain\Rooms\InitiatedBy::Assistant, null, 'test:window-reader', null,
            );
            PHP, [$a->id, $customer['room']]);
        AppProcess::waitUntilBlocked('window_reader', 1, [$reader]);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$scopeKey]);
    }
    $writer->wait();
    $reader->wait();

    expect($writer->isSuccessful())->toBeTrue(AppProcess::output($writer))
        ->and(trim($writer->getOutput()))->toBe('ok')
        ->and($reader->isSuccessful())->toBeTrue(AppProcess::output($reader));
})->with([
    'okno zpráv' => ['initiation_window', ['week' => [6 => [['09:00', '12:00']]]]],
    'připomínky o víkendu' => ['weekend_reminders', ['allowed' => true]],
]);
