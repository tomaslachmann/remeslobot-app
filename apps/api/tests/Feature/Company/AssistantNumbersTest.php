<?php

use App\Domain\Company\Numbers\AssistantNumbers;
use Illuminate\Support\Str;

/*
 * Číslo parťáka a firma z konfigurace (#1033): do zprovoznění funkcionality jedno číslo.
 * Firmu dostane jen číslo parťáka, číslo jen jeho firma.
 */

const ASSISTANT_NUMBER_COMPANY = '0194f0aa-0000-7000-8000-000000001033';

beforeEach(function () {
    $this->company = ASSISTANT_NUMBER_COMPANY;
    config(['vonage.assistant_number' => ['number' => '+420910000001', 'company_id' => $this->company]]);
    $this->numbers = app(AssistantNumbers::class);
});

it('číslo parťáka patří firmě z konfigurace, cizí číslo nikomu', function () {
    expect($this->numbers->companyFor('+420910000001'))->toBe($this->company)
        ->and($this->numbers->companyFor('+420910000002'))->toBeNull()
        ->and($this->numbers->companyFor('420910000001'))->toBeNull()
        ->and($this->numbers->companyFor(''))->toBeNull();
});

it('číslo parťáka dostane jen jeho firma', function () {
    expect($this->numbers->numberOf($this->company))->toBe('+420910000001')
        ->and($this->numbers->numberOf((string) Str::uuid()))->toBeNull()
        ->and($this->numbers->numberOf(''))->toBeNull();
});

it('bez čísla nebo bez firmy v konfiguraci nepatří nic nikomu', function (?string $number, ?string $company) {
    config(['vonage.assistant_number' => ['number' => $number, 'company_id' => $company]]);

    expect($this->numbers->companyFor('+420910000001'))->toBeNull()
        ->and($this->numbers->companyFor(''))->toBeNull()
        ->and($this->numbers->numberOf($this->company))->toBeNull()
        ->and($this->numbers->numberOf(''))->toBeNull();
})->with([
    'bez čísla' => [null, ASSISTANT_NUMBER_COMPANY],
    'prázdné číslo' => ['', ASSISTANT_NUMBER_COMPANY],
    'bez firmy' => ['+420910000001', null],
    'prázdná firma' => ['+420910000001', ''],
]);
