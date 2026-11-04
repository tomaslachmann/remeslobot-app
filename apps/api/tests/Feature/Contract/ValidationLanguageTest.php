<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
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

it('pravidla, která jmenují jiné pole, ho jmenují slovem „pole“ kvůli shodě rodu', function () {
    // Jméno pole má jakýkoli rod (IČO, název, datum), shodu drží jen slovo „pole“ před ním (#359).
    // Pravidla bere ze souboru a o tom, zda zástupný symbol (`:values`, `:other`, `:date`,
    // `:value`…) nese pole, nebo hodnotu, rozhodne framework svým nahrazením: jméno pole přeloží
    // na `$name`, hodnotu nechá. Druhé pole v datech chybí, takže jméno dosadí i `gt`/`lt` (#378).
    // Dvojčata v `compared_to_field` se ověří přes pravidlo, ke kterému patří.
    $name = '[jméno pole]';
    $validator = Validator::make([], [], [], ['other_field' => $name]);
    $lines = Arr::dot(Arr::except(require lang_path('cs/validation.php'), ['custom', 'attributes', 'compared_to_field']));

    $naming = [];
    foreach ($lines as $key => $line) {
        $rule = Str::before($key, '.');
        $message = $validator->makeReplacements($line, 'field', Str::studly($rule), ['other_field', 'value']);
        if (Str::contains($message, $name)) {
            $naming[$key] = $message;
        }
    }
    $withoutField = array_filter($naming, fn (string $message) => substr_count($message, $name)
        !== preg_match_all('/(?<!\S)pol(?:e|i|em|í:) '.preg_quote($name, '/').'/u', $message));

    expect(array_keys($naming))->toContain('required_with', 'missing_with', 'prohibits', 'same', 'after', 'date_equals', 'gt.numeric', 'lte.array')
        ->and($withoutField)->toBe([]);
});

it('porovnání s hodnotou jmenuje hodnotu, porovnání s jiným polem slovem „pole“', function (array $data, string $rule, string $message) {
    // Jméno jiného pole dosadí Laravel u data vždy, u velikosti jen když druhé pole nemá hodnotu.
    $validator = Validator::make($data, ['end' => $rule], ['end.lt' => 'Vlastní text: :value.'], ['end' => 'konec', 'start' => 'začátek']);

    expect($validator->errors()->all())->toBe([$message]);
})->with([
    'datum po datu' => [['end' => '2026-01-01'], 'date|after:2026-01-01', 'Pole konec musí být datum po 2026-01-01.'],
    'datum po poli' => [['end' => '2026-01-01', 'start' => '2026-02-01'], 'date|after:start', 'Pole konec musí být datum po datu z pole začátek.'],
    'datum stejné jako v poli' => [['end' => '2026-01-01', 'start' => '2026-02-01'], 'date|date_equals:start', 'Pole konec musí být stejné datum jako v poli začátek.'],
    'číslo větší než číslo' => [['end' => 0], 'numeric|gt:0', 'Pole konec musí být větší než 0.'],
    'číslo větší než vyplněné pole' => [['end' => 1, 'start' => 5], 'numeric|gt:start', 'Pole konec musí být větší než 5.'],
    'číslo větší než prázdné pole' => [['end' => 1], 'numeric|gt:start', 'Pole konec musí být větší než pole začátek.'],
    'seznam s nejvýš tolika položkami jako prázdné pole' => [['end' => [1]], 'array|lte:start', 'Pole konec nesmí mít víc položek než pole začátek.'],
    'vlastní text zůstane' => [['end' => 5], 'numeric|lt:start', 'Vlastní text: začátek.'],
]);

it('každé pole, které API přijímá, má české jméno', function () {
    // Validace hledá jména polí v `validation.attributes` po rozbalení tečkou.
    $names = Arr::dot(trans('validation.attributes', [], 'cs'));
    $missing = array_values(array_filter(RequestFields::all(), fn (string $field) => ! is_string($names[$field] ?? null)));

    expect(RequestFields::all())->toContain('phone', 'dic', 'date', 'consents.*.name')
        ->and($missing)->toBe([]);
});
