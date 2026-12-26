<?php

use App\Domain\Ai\Spending\MonthlySpend;
use App\Domain\Ai\Spending\SpeechSpend;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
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

    // Oba pokusy patří v Praze do ledna. První ještě za prosincovou cenu, druhý už za lednovou.
    $before = new DateTimeImmutable('2026-12-31T23:59:59Z');
    $after = new DateTimeImmutable('2027-01-01T01:00:00+01:00');
    $speech->record($company->id, $id, $before, SPEECH_MODEL, 1000, 1000);
    $speech->record($company->id, (string) Str::uuid7(), $after, SPEECH_MODEL, 1000, 1000);
    $speech->record($company->id, $id, $before, SPEECH_MODEL, 1000, 1000);

    $monthly = CompanyContext::run($company->id, fn () => app(MonthlySpend::class)->hellers($company->id, LocalDate::fromString($day)));
    expect(CompanySpends::of($company)->pluck('cost_microusd', 'mode')->all())->toBe(['speech' => 19_500, 'tradesman' => 50_000])
        ->and($monthly)->toBe(139)
        ->and(CompanySpends::of($other))->toBeEmpty();
});

it('přerušená řeč započte známé tokeny a chybějící spotřebu označí jednou', function () {
    $company = Companies::create('Hájek podlahy');
    $speech = app(SpeechSpend::class);
    $at = new DateTimeImmutable('2027-01-02T09:00:00Z');
    $id = (string) Str::uuid7();
    $speech->record($company->id, (string) Str::uuid7(), $at, SPEECH_MODEL, 10, 0);
    $speech->record($company->id, $id, $at, SPEECH_MODEL, 0, 0);
    $speech->record($company->id, $id, $at, SPEECH_MODEL, 0, 0);

    $row = CompanySpends::of($company)->sole();
    expect($row->cost_microusd)->toBe(10)
        ->and($row->unknown_usage_calls)->toBe(1);
});

it('neplatný výkaz řeči nezmění útratu', function (string $model, int $input, int $audio) {
    $company = Companies::create('Hájek podlahy');
    expect(fn () => app(SpeechSpend::class)->record($company->id, (string) Str::uuid7(), new DateTimeImmutable, $model, $input, $audio))
        ->toThrow(InvalidArgumentException::class);
    expect(CompanySpends::of($company))->toBeEmpty();
})->with([
    ['claude-sonnet-5-5', 10, 20],
    ['unknown', 10, 20],
    [SPEECH_MODEL, -1, 20],
    [SPEECH_MODEL, 10, -1],
]);
