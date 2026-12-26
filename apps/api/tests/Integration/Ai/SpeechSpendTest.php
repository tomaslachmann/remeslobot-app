<?php

use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Spending\SpeechSpend;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\HardCap\HardCapReason;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanySpends;

uses(CleanDatabase::class);

const SPEECH_MODEL = 'gemini-3.8-flash-lite-tts';

it('hlas a tahy patří do jednoho měsíce firmy, opakované doručení nezapočte hlas dvakrát', function () {
    [$company, $other] = Companies::two();
    $day = '2027-01-01';
    CompanySpends::rate($day, 20_000);
    CompanySpends::spent($company, $day, 50_000, 'tradesman');
    $speech = app(SpeechSpend::class);
    $id = (string) Str::uuid7();

    // Oba pokusy patří v Praze do ledna, i když první proběhl ještě 31. 12. UTC.
    $before = new DateTimeImmutable('2026-12-31T23:59:59Z');
    $after = new DateTimeImmutable('2027-01-01T01:00:00+01:00');
    $speech->record($company->id, $id, $before, SPEECH_MODEL, 1000, 1000);
    $speech->record($company->id, (string) Str::uuid7(), $after, SPEECH_MODEL, 1000, 1000);
    $speech->record($company->id, $id, $before, SPEECH_MODEL, 1000, 1000);

    $monthly = CompanyContext::run($company->id, fn () => app(MonthlySpend::class)->hellers($company->id, LocalDate::fromString($day)));
    expect(CompanySpends::of($company)->pluck('cost_microusd', 'mode')->all())->toBe(['speech' => 26_000, 'tradesman' => 50_000])
        ->and($monthly)->toBe(152)
        ->and(CompanySpends::of($other))->toBeEmpty();
});

it('spotřeba řeči: ohlášené tokeny přesně, chybějící zvuk odhadem z délky, bez délky jako neznámý', function (array $usage, int $cost, int $estimated, int $unknown) {
    $company = Companies::create('Hájek podlahy');
    app(SpeechSpend::class)->record($company->id, (string) Str::uuid7(), new DateTimeImmutable, SPEECH_MODEL, ...$usage);

    $day = CompanySpends::of($company)->sole();
    expect([$day->cost_microusd, $day->estimated_calls, $day->unknown_usage_calls])->toBe([$cost, $estimated, $unknown]);
})->with([
    'tokeny mají přednost před délkou' => [[100, 50, 60_000], 700, 0, 0],
    'délka, započatý token nahoru' => [[100, 0, 1001], 412, 1, 0],
    'délka bez jakýchkoli tokenů' => [[0, 0, 2000], 600, 1, 0],
    'jen text, zvuk neznámý' => [[100, 0], 100, 0, 1],
    'nic' => [[0, 0], 0, 0, 1],
]);

it('hlas mimo ceník řeči se započte nejdražším známým hlasem a spustí alarm', function (string $model) {
    $company = Companies::create('Hájek podlahy');
    $alarms = CompanySpends::captureAlarms();
    app(SpeechSpend::class)->record($company->id, (string) Str::uuid7(), new DateTimeImmutable, $model, 100, 100);

    $day = CompanySpends::of($company)->sole();
    // 100 × 1 + 100 × 18
    expect([$day->cost_microusd, $day->estimated_calls, $day->unknown_usage_calls])->toBe([1900, 1, 0])
        ->and($alarms)->toHaveCount(1)
        ->and($alarms[0][0])->toContain('mimo ceník')
        ->and($alarms[0][1])->toBe(['company_id' => $company->id, 'model' => $model, 'purpose' => 'speech']);
})->with(['neznámý' => 'gemini-9-tts', 'textový model' => 'claude-sonnet-5-5']);

it('hlas, který překročí tvrdý strop, přepne firmu do úsporného režimu bez dalšího volání modelu', function () {
    $company = Companies::create('Hájek podlahy');
    CompanySpends::spentToday($company, 299);

    // 0,10 USD = 2 Kč: měsíc je na 301 Kč.
    app(SpeechSpend::class)->record($company->id, (string) Str::uuid7(), new DateTimeImmutable, SPEECH_MODEL, 100_000, 0);
    expect(Companies::find($company->id)->mode)->toBe(CompanyMode::Trial);

    CompanySpends::work();

    $fresh = Companies::find($company->id);
    expect([$fresh->mode, $fresh->mode_reason])->toBe([CompanyMode::Reduced, HardCapReason::NAME]);
});

it('selhaný zápis řeči dopíše fronta s ID a dnem výkazu a pohlídá strop; opakovaný výkaz se nepřičte', function () {
    $company = Companies::create('Hájek podlahy');
    $alarms = CompanySpends::captureAlarms();
    $id = (string) Str::uuid7();
    $at = new DateTimeImmutable('2027-01-02T09:00:00Z');
    $record = fn () => app(SpeechSpend::class)->record($company->id, $id, $at, SPEECH_MODEL, 100, 100);

    $owner = DB::connection(Connections::OWNER);
    $owner->statement('alter table company_spend_days rename to company_spend_days_off');
    try {
        $record();
    } finally {
        $owner->statement('alter table company_spend_days_off rename to company_spend_days');
    }

    expect($alarms)->toHaveCount(1)
        ->and($alarms[0][0])->toContain('dopíše ji fronta')
        ->and($alarms[0][1])->toMatchArray(['call_id' => $id, 'occurred_at' => '2027-01-02T09:00:00+00:00', 'mode' => 'speech', 'cost_microusd' => 1300])
        ->and($alarms[0][1]['reason'])->toContain('42P01')->not->toContain($id);

    CompanySpends::work();
    expect(CompanySpends::queue()->sole()->payload)->toContain('WatchCompanySpend');
    $record();

    $day = CompanySpends::of($company)->sole();
    expect([$day->local_date, $day->cost_microusd])->toBe(['2027-01-02', 1300]);
});

it('neplatný výkaz řeči nezmění útratu', function (string $id, int ...$usage) {
    $company = Companies::create('Hájek podlahy');
    expect(fn () => app(SpeechSpend::class)->record($company->id, $id, new DateTimeImmutable, SPEECH_MODEL, ...$usage))
        ->toThrow(InvalidArgumentException::class);
    expect(CompanySpends::of($company))->toBeEmpty();
})->with([
    ['x', 10, 20],
    ['018f0000-0000-7000-8000-000000000001', -1, 20],
    ['018f0000-0000-7000-8000-000000000001', 10, -1],
    ['018f0000-0000-7000-8000-000000000001', 10, 0, -1],
]);
