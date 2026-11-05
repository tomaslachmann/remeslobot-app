<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Usage;
use Illuminate\Support\Facades\Log;
use Tests\Support\CistaDatabaze;
use Tests\Support\CompanySpends;
use Tests\Support\Firmy;
use Tests\Support\ModelCallRecords;

/*
 * Selhání logu nesmí shodit zápis útraty ani zaplacené volání (#233). Log je opravdu rozbitý: kanál
 * míří do souboru, který nejde otevřít, takže `Log::critical` i `report()` vyhodí výjimku.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    config(['logging.default' => 'broken', 'logging.channels.broken' => ['driver' => 'single', 'path' => '/proc/nonexistent/broken.log']]);
    Log::forgetChannel('broken');
    $this->errorLog = tempnam(sys_get_temp_dir(), 'spend-alarm');
    expect(fn () => Log::critical('rozbitý log'))->toThrow(UnexpectedValueException::class);
});

afterEach(function () {
    unlink($this->errorLog);
});

it('model mimo ceník: rozbitý log neshodí volání a záznam i útrata se zapíšou', function () {
    // Až v těle testu: PHPUnit si `error_log` nastavuje sám po setUp a na konci ho vrátí.
    ini_set('error_log', $this->errorLog);
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'model-mimo-cenik']);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(ModelCallRecords::callFor($a)->text())->toBe('ok')
        ->and(ModelCallRecords::all())->toHaveCount(1)
        ->and(CompanySpends::costOf($a))->toBe(2000)
        ->and(file_get_contents($this->errorLog))->toContain('mimo ceník')->toContain($a->id);
});

it('selhaná transakce: rozbitý log neshodí volání, job se zařadí a útrata se dopíše', function () {
    ini_set('error_log', $this->errorLog);
    $a = Firmy::vytvor('Hájek podlahy');
    config(['ai.model' => 'claude-sonnet-5-5', 'ai.calls.retention_days' => 31]);
    FakeModel::swap([Reply::withText('ok', new Usage(inputTokens: 1000))]);

    expect(ModelCallRecords::callFor($a)->text())->toBe('ok')
        ->and(ModelCallRecords::all())->toHaveCount(0)
        ->and(CompanySpends::queue()->count())->toBe(1)
        ->and(file_get_contents($this->errorLog))->toContain('dopíše ji fronta')->toContain('"cost_microusd":2000');

    CompanySpends::work();

    expect(CompanySpends::costOf($a))->toBe(2000);
});
