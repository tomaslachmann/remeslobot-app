<?php

use App\Domain\Sms\Drivers\Fake\FakeSmsSender;
use App\Domain\Users\Methods\Phone\PhoneCodes;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;

uses(CistaDatabaze::class);

/** Ověření kódu v samostatném procesu; vypíše výsledek (`ok` nebo kód odmítnutí). */
const VERIFY_CODE = <<<'PHP'
    DB::statement("set application_name = 'phone-code'");
    try {
        echo app(App\Domain\Users\Methods\Phone\PhoneCodes::class)->verify($argv[1], $argv[2], fn () => 'ok');
    } catch (App\Domain\Users\SignIn\SignInRejected $e) {
        echo $e->reasonCode;
    }
    PHP;

/**
 * Pustí souběžné pokusy, až když všechny čekají na zámek řádku kódu, a vrátí jejich výsledky.
 *
 * @param  list<string>  $codes
 * @return list<string>
 */
function concurrentAttempts(string $phone, array $codes): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $owner->select('select id from sign_in_codes for update');
    $processes = array_map(fn (string $code) => AppProcess::start(VERIFY_CODE, [$phone, $code]), $codes);
    try {
        AppProcess::waitUntilBlocked('phone-code', count($processes), $processes);
    } finally {
        $owner->rollBack();
    }

    return array_map(function (Process $process) {
        $process->wait();

        return trim($process->getOutput()).trim($process->getErrorOutput());
    }, $processes);
}

it('souběžné špatné pokusy se počítají všechny: po pěti je číslo zamčené', function () {
    $phone = '+420777123456';
    app(PhoneCodes::class)->send($phone);
    $wrong = str_ends_with((string) app(FakeSmsSender::class)->lastTo($phone), '000000') ? '111111' : '000000';

    $results = concurrentAttempts($phone, array_fill(0, 7, $wrong));

    expect(array_count_values($results))->toEqual(['invalid_code' => 4, 'locked' => 3])
        ->and(DB::table('sign_in_codes')->value('locked_until'))->not->toBeNull();
});

it('souběžně použitý správný kód projde jen jednou', function () {
    $phone = '+420777123457';
    app(PhoneCodes::class)->send($phone);
    preg_match('/(\d{6})$/', (string) app(FakeSmsSender::class)->lastTo($phone), $code);

    $results = concurrentAttempts($phone, array_fill(0, 3, $code[1]));

    expect(array_count_values($results))->toEqual(['ok' => 1, 'invalid_code' => 2]);
});
