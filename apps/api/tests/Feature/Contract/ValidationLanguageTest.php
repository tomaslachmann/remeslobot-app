<?php

use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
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
            'message' => 'Plátce DPH musí vyplnit DIČ.',
            'errors' => ['dic' => ['Plátce DPH musí vyplnit DIČ.']],
        ]);
});

it('den rozhovoru s neplatným datem odmítne česky', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->getJson("/api/companies/{$company}/conversation/day?date=2026-13-45")
        ->assertUnprocessable()->assertExactJson([
            'message' => 'Pole datum musí mít tvar RRRR-MM-DD.',
            'errors' => ['date' => ['Pole datum musí mít tvar RRRR-MM-DD.']],
        ]);
});

it('hledání v registru podle IČO i jména odmítne česky a ve shodě rodu', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->postJson("/api/companies/{$company}/business-register/search", ['ico' => '27082440', 'name' => 'Jan'])
        ->assertUnprocessable()->assertExactJson([
            'message' => 'Když je vyplněno pole IČO, nesmí být vyplněno pole název.',
            'errors' => ['ico' => ['Když je vyplněno pole IČO, nesmí být vyplněno pole název.']],
        ]);
    $this->withToken($token)->postJson("/api/companies/{$company}/business-register/search", [])
        ->assertUnprocessable()->assertExactJson([
            'message' => 'Pole IČO je povinné, když není vyplněno pole název. (a ještě 1 chyba)',
            'errors' => [
                'ico' => ['Pole IČO je povinné, když není vyplněno pole název.'],
                'name' => ['Pole název je povinné, když není vyplněno pole IČO.'],
            ],
        ]);
});

it('jméno člověka při přihlášení není název', function () {
    $this->postJson('/api/auth/apple', ['name' => str_repeat('a', 121)])->assertUnprocessable()
        ->assertJsonPath('errors.name', ['Pole jméno smí mít nejvýš 120 znaků.']);
});

it('souhrn víc chyb skloňuje počet zbylých česky', function (int $more, string $summary) {
    $messages = array_fill_keys(array_map(fn (int $field) => "field{$field}", range(0, $more)), ['Chyba.']);

    expect(ValidationException::withMessages($messages)->getMessage())->toBe("Chyba. {$summary}");
})->with([
    'jedna' => [1, '(a ještě 1 chyba)'],
    'dvě' => [2, '(a ještě 2 chyby)'],
    'čtyři' => [4, '(a ještě 4 chyby)'],
    'pět' => [5, '(a ještě 5 chyb)'],
    'jedenáct' => [11, '(a ještě 11 chyb)'],
]);

it('jazyk i záložní jazyk je čeština', function () {
    expect(config('app.locale'))->toBe('cs')->and(config('app.fallback_locale'))->toBe('cs');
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
