<?php

use App\Domain\Company\Numbers\Configured\ConfiguredAssistantNumbers;
use App\Domain\Company\Numbers\InternationalNumber;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
 * Číslo parťáka a firma z konfigurace (#1033): do zprovoznění funkcionality jedno číslo.
 * Firmu dostane jen číslo parťáka (v E.164 i v tvaru operátora), číslo jen jeho firma.
 */

const ASSISTANT_NUMBER_COMPANY = '0194f0aa-0000-7000-8000-000000001033';

beforeEach(function () {
    $this->company = ASSISTANT_NUMBER_COMPANY;
    config(['vonage.assistant_number' => ['number' => '+420601000001', 'company_id' => $this->company]]);
    $this->numbers = app(ConfiguredAssistantNumbers::class);
});

it('číslo parťáka patří firmě z konfigurace, cizí číslo nikomu', function () {
    expect($this->numbers->companyFor('+420601000001'))->toBe($this->company)
        ->and($this->numbers->companyFor('+420601000002'))->toBeNull()
        ->and($this->numbers->companyFor('+4915112345678'))->toBeNull()
        ->and($this->numbers->companyFor('nesmysl'))->toBeNull()
        ->and($this->numbers->companyFor(''))->toBeNull();
});

it('číslo parťáka v tvaru Vonage (bez +) najde tutéž firmu', function () {
    expect($this->numbers->companyFor('420601000001'))->toBe($this->company)
        ->and($this->numbers->companyFor('420601000002'))->toBeNull();
});

it('číslo parťáka dostane jen jeho firma, i s UUID velkými písmeny', function () {
    expect($this->numbers->numberOf($this->company))->toBe('+420601000001')
        ->and($this->numbers->numberOf(strtoupper($this->company)))->toBe('+420601000001')
        ->and($this->numbers->numberOf((string) Str::uuid()))->toBeNull()
        ->and($this->numbers->numberOf(''))->toBeNull();
});

it('UUID firmy a číslo v konfiguraci se normalizují', function () {
    config(['vonage.assistant_number' => ['number' => '420601000001', 'company_id' => strtoupper(ASSISTANT_NUMBER_COMPANY)]]);

    expect($this->numbers->companyFor('+420601000001'))->toBe(ASSISTANT_NUMBER_COMPANY)
        ->and($this->numbers->numberOf(ASSISTANT_NUMBER_COMPANY))->toBe('+420601000001');
});

it('bez čísla nebo bez firmy v konfiguraci nepatří nic nikomu', function (?string $number, ?string $company) {
    config(['vonage.assistant_number' => ['number' => $number, 'company_id' => $company]]);

    expect($this->numbers->companyFor('+420601000001'))->toBeNull()
        ->and($this->numbers->companyFor(''))->toBeNull()
        ->and($this->numbers->numberOf(ASSISTANT_NUMBER_COMPANY))->toBeNull()
        ->and($this->numbers->numberOf(''))->toBeNull();
})->with([
    'bez čísla' => [null, ASSISTANT_NUMBER_COMPANY],
    'prázdné číslo' => ['', ASSISTANT_NUMBER_COMPANY],
    'bez firmy' => ['+420601000001', null],
    'prázdná firma' => ['+420601000001', ''],
]);

it('neplatné UUID nebo číslo v konfiguraci nepatří nikomu a jednou se nahlásí', function (string $number, string $company) {
    Log::spy();
    config(['vonage.assistant_number' => ['number' => $number, 'company_id' => $company]]);

    expect($this->numbers->companyFor('+420601000001'))->toBeNull()
        ->and($this->numbers->numberOf($company))->toBeNull();
    Log::shouldHaveReceived('critical')->once();
})->with([
    'neplatné UUID' => ['+420601000001', 'firma-1'],
    'neplatné číslo' => ['+4206010', ASSISTANT_NUMBER_COMPANY],
]);

it('převod čísla operátora do E.164 je na jednom místě', function () {
    expect(InternationalNumber::e164('420601000001'))->toBe('+420601000001')
        ->and(InternationalNumber::e164('+420 601 000 001'))->toBe('+420601000001')
        ->and(InternationalNumber::e164('4915112345678'))->toBe('+4915112345678')
        ->and(InternationalNumber::e164('123'))->toBeNull()
        ->and(InternationalNumber::e164(''))->toBeNull();
});
