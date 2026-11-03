<?php

use Illuminate\Support\Arr;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Contract\RequestFields;

/*
 * Texty validace (#355): mobil ukazuje `message` odmítnutí řemeslníkovi, takže `message`
 * i `errors` jsou česky a se jmény polí pro člověka.
 */

it('vyžádání kódu bez čísla odmítne česky', function () {
    $this->postJson('/api/auth/phone/code', [])->assertUnprocessable()->assertExactJson([
        'message' => 'Pole telefonní číslo je povinné.',
        'errors' => ['phone' => ['Pole telefonní číslo je povinné.']],
    ]);
});

it('plátce DPH bez DIČ odmítne česky', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->putJson("/api/companies/{$company}/details", ['name' => 'Jan', 'vat_payer' => true, 'version' => 1])
        ->assertUnprocessable()->assertExactJson([
            'message' => 'Pole DIČ je povinné, když je zvoleno plátce DPH.',
            'errors' => ['dic' => ['Pole DIČ je povinné, když je zvoleno plátce DPH.']],
        ]);
});

it('den rozhovoru s neplatným datem odmítne česky', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->getJson("/api/companies/{$company}/conversation/day?date=2026-13-45")
        ->assertUnprocessable()->assertExactJson([
            'message' => 'Pole datum musí mít tvar Y-m-d.',
            'errors' => ['date' => ['Pole datum musí mít tvar Y-m-d.']],
        ]);
});

it('víc chyb najednou shrne česky', function () {
    $this->postJson('/api/auth/phone', [])->assertUnprocessable()
        ->assertJsonPath('message', fn (string $message) => preg_match('/^Pole .+ je povinné\. \(a ještě \d+ chyb[ay]?\)$/u', $message) === 1);
});

it('každé pravidlo validace frameworku má český text', function () {
    $english = require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
    $czech = require lang_path('cs/validation.php');
    $rules = fn (array $lines) => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));

    expect(array_values(array_diff($rules($english), $rules($czech))))->toBe([]);
});

it('každé pole, které API přijímá, má české jméno', function () {
    // Validace hledá jména polí v `validation.attributes` po rozbalení tečkou.
    $names = Arr::dot(trans('validation.attributes', [], 'cs'));
    $missing = array_values(array_filter(RequestFields::all(), fn (string $field) => ! is_string($names[$field] ?? null)));

    expect(RequestFields::all())->toContain('phone', 'dic', 'date', 'consents.*.name')
        ->and($missing)->toBe([]);
});
