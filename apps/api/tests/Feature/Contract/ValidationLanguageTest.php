<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Contract\RequestFields;
use Tests\Support\Http\IdempotencyKey;

/*
 * Texty validace (#355): mobil ukazuje `message` odmítnutí řemeslníkovi, takže `message`
 * i `errors` jsou česky a se jmény polí pro člověka.
 */

/**
 * Anglické texty validace z Laravelu: jediné místo s cestou k souboru frameworku (#390).
 *
 * @return array<string, mixed>
 */
function frameworkValidationLines(): array
{
    return require base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/validation.php');
}

it('vyžádání kódu bez čísla odmítne česky', function () {
    $this->postJson('/api/auth/phone/code', [])->assertUnprocessable()->assertExactJson([
        'message' => 'Pole telefonní číslo je povinné.',
        'errors' => ['phone' => ['Pole telefonní číslo je povinné.']],
    ]);
});

it('plátce DPH bez DIČ odmítne česky', function () {
    ['token' => $token, 'company' => $company] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->putJson("/api/companies/{$company}/details", ['name' => 'Jan', 'vat_payer' => true, 'registry_entry' => null, 'version' => 1], IdempotencyKey::header())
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
        ->assertJsonPath('errors.name', ['Pole jméno nesmí mít víc znaků než 120.']);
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
    $english = frameworkValidationLines();
    $czech = require lang_path('cs/validation.php');
    $rules = fn (array $lines) => array_keys(Arr::dot(Arr::except($lines, ['custom', 'attributes'])));

    expect(array_values(array_diff($rules($english), $rules($czech))))->toBe([]);
});

it('pravidla, která jmenují jiné pole, ho jmenují slovem „pole“ kvůli shodě rodu', function () {
    // Jméno pole má jakýkoli rod (IČO, název, datum), shodu drží jen slovo „pole“ před ním (#359).
    // Pravidla bere ze souboru a o tom, zda `:values`/`:other` je pole, nebo hodnota, rozhodne
    // framework svým nahrazením: jméno pole přeloží na `$name`, hodnotu nechá.
    $name = '[jméno pole]';
    $validator = Validator::make([], [], [], ['other_field' => $name]);
    $lines = Arr::dot(Arr::except(require lang_path('cs/validation.php'), ['custom', 'attributes']));
    $withPlaceholder = array_filter($lines, fn (string $line) => Str::contains($line, [':values', ':other']));

    $naming = [];
    foreach ($withPlaceholder as $key => $line) {
        $rule = Str::before($key, '.');
        $message = $validator->makeReplacements($line, 'field', Str::studly($rule), ['other_field', 'value']);
        if (Str::contains($message, $name)) {
            $naming[$key] = $message;
        }
    }
    $withoutField = array_filter($naming, fn (string $message) => substr_count($message, $name)
        !== preg_match_all('/(?<!\S)pol(?:e|i|em|í:) '.preg_quote($name, '/').'/u', $message));

    expect(array_keys($naming))->toContain('required_with', 'missing_with', 'prohibits', 'same')
        ->and($withoutField)->toBe([]);
});

it('číslo, datum ani jméno jiného pole se v textu s ničím neshoduje', function () {
    // Dosazená hodnota stojí sama za spojovacím slovem našich šablon, ne za předložkou ani před
    // podstatným jménem („aspoň :min položek“), takže text platí pro 1, 3 i 5 i pro jméno pole
    // libovolného rodu (#378, #388). Test hlídá stavbu šablon v datech, ne češtinu (ADR 0041):
    // před zástupným symbolem je mezera a spojovací slovo, za ním konec věty nebo mezera
    // a další spojovací slovo.
    $connectors = ['než', 'jako', 'od', 'do', 'přesně', 'hodnotu', 'násobkem'];
    // Regex hledá jen naše zástupné symboly (identifikátory jako `:min`), ne česká slova, takže
    // ADR 0041 neporušuje. Symbol najde i slepený s nezlomitelnou mezerou, pomlčkou či závorkou,
    // i s velkým písmenem: Laravel číselné symboly dosazuje jen malými písmeny, takže `:Max`
    // by uživatel uviděl doslova a test ho musí shodit jako neznámý (#390).
    $token = '/:[a-zA-Z_]+/';
    // Symboly bere z toho, co dosazuje Laravel (#378). Každý symbol frameworku je buď vynechaný
    // tady, nebo ho test v našich šablonách opravdu zkontroloval (#390); nový symbol frameworku,
    // který naše šablony nemají, test shodí, dokud ho někdo nedoplní do šablony, nebo sem.
    $excluded = [
        ':attribute', // jméno tohoto pole stojí za slovem „Pole“
        ':values', ':other', // jméno jiného pole nebo výčet hlídá test se slovem „pole“ (#367)
        ':format', ':encoding', // tvar a kódování nejsou číslo, stojí za „tvar“ a „kódování“
        ':decimal', // může to být rozsah „1-4“; hlídá ho přesný text v testu čísel 1, 3 i 5
    ];
    // Symboly, které framework nedosazuje, ale dosadí naše vlastní pravidlo nebo replacer. Dnes
    // žádné nejsou; každý sem patří s komentářem, které pravidlo ho dosazuje. Jiný neznámý symbol
    // (třeba překlep) test shodí (#390). Seznam jen říká, že symbol známe; o kontrole stavby
    // rozhoduje `$excluded` stejně jako u symbolů frameworku. Vlastní číselný symbol tedy stojí
    // jen tady a jeho stavbu test hlídá; vlastní symbol, který není číslo (třeba jméno pole),
    // stojí tady i v `$excluded` s komentářem, co ho hlídá.
    $own = [];
    preg_match_all($token, implode("\n", array_filter(Arr::dot(frameworkValidationLines()), is_string(...))), $inFramework);
    $framework = array_values(array_unique($inFramework[0]));
    $lines = Arr::dot(Arr::except(require lang_path('cs/validation.php'), ['attributes']));

    $used = [];
    $checked = [];
    $classified = [];
    $misplaced = [];
    foreach ($lines as $key => $line) {
        preg_match_all($token, $line, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$placeholder, $offset]) {
            $used[] = $placeholder;
            if (in_array($placeholder, $excluded, true)) {
                continue;
            }
            // Stavbu hlídá u každého nevynechaného symbolu, i u neznámého (#390).
            $checked[] = $key;
            $classified[] = $placeholder;
            $head = substr($line, 0, $offset);
            $tail = substr($line, $offset + strlen($placeholder));
            $before = str_ends_with($head, ' ') && in_array(Str::afterLast(substr($head, 0, -1), ' '), $connectors, true);
            $after = in_array(substr($tail, 0, 1), ['.', ','], true)
                || (str_starts_with($tail, ' ') && in_array(Str::before(substr($tail, 1), ' '), $connectors, true));
            if (! $before || ! $after) {
                $misplaced[$key] = $line;
            }
        }
    }

    $unclassified = array_values(array_diff($framework, $excluded, $classified));
    $unknown = array_values(array_unique(array_diff($used, $framework, $own)));

    expect($unclassified)->toBe([]) // každý symbol frameworku je vynechaný, nebo zkontrolovaný
        ->and(array_values(array_diff($excluded, $framework, $own)))->toBe([]) // výjimky nezastaraly
        ->and(array_values(array_diff($own, $used)))->toBe([]) // vlastní symbol šablony ještě mají
        ->and(array_values(array_intersect($own, $framework)))->toBe([]) // a framework ho nedosazuje
        ->and($unknown)->toBe([]) // symbol, který framework ani naše pravidlo nedosazuje
        ->and($checked)->toContain('after', 'date_equals', 'between.string', 'size.array', 'digits', 'min_digits', 'gt.string', 'lte.file', 'max.numeric')
        ->and($misplaced)->toBe([]);
});

it('hláška s číslem platí pro 1, 3 i 5', function (string $type, string $rule, array $parameters, string $message) {
    // Zástupné `%d` v parametrech i v očekávaném textu nahradí každé z čísel (#388).
    $values = ['string' => 'x', 'array' => [], 'numeric' => 0, 'file' => UploadedFile::fake()->create('a.pdf', 1)];

    $rendered = [];
    $expected = [];
    foreach ([1, 3, 5] as $number) {
        $validator = Validator::make(['end' => $values[$type]], ['end' => $type], [], ['end' => 'konec']);
        $validator->addFailure('end', $rule, array_map(fn (string $parameter) => sprintf($parameter, $number), $parameters));
        $rendered[$number] = $validator->errors()->first('end');
        $expected[$number] = sprintf($message, $number);
    }

    expect($rendered)->toBe($expected);
})->with([
    'min, text' => ['string', 'Min', ['%d'], 'Pole konec nesmí mít méně znaků než %d.'],
    'min, číslo' => ['numeric', 'Min', ['%d'], 'Pole konec nesmí být menší než %d.'],
    'max, seznam' => ['array', 'Max', ['%d'], 'Pole konec nesmí mít víc položek než %d.'],
    'max, soubor' => ['file', 'Max', ['%d'], 'Pole konec nesmí mít víc kilobajtů než %d.'],
    'between, text' => ['string', 'Between', ['%d', '10'], 'Pole konec musí mít počet znaků od %d do 10.'],
    'between, číslo' => ['numeric', 'Between', ['%d', '10'], 'Pole konec musí být od %d do 10.'],
    'size, seznam' => ['array', 'Size', ['%d'], 'Pole konec musí mít počet položek přesně %d.'],
    'size, soubor' => ['file', 'Size', ['%d'], 'Pole konec musí mít velikost v kilobajtech přesně %d.'],
    'digits' => ['string', 'Digits', ['%d'], 'Pole konec musí mít počet číslic přesně %d.'],
    'digits_between' => ['string', 'DigitsBetween', ['%d', '10'], 'Pole konec musí mít počet číslic od %d do 10.'],
    'min_digits' => ['string', 'MinDigits', ['%d'], 'Pole konec nesmí mít méně číslic než %d.'],
    'max_digits' => ['string', 'MaxDigits', ['%d'], 'Pole konec nesmí mít víc číslic než %d.'],
    'decimal' => ['numeric', 'Decimal', ['%d'], 'Pole konec musí mít počet desetinných míst %d.'],
    'decimal s rozsahem' => ['numeric', 'Decimal', ['%d', '4'], 'Pole konec musí mít počet desetinných míst %d-4.'],
    'gt, text' => ['string', 'Gt', ['%d'], 'Pole konec musí mít víc znaků než %d.'],
    'gte, seznam' => ['array', 'Gte', ['%d'], 'Pole konec nesmí mít méně položek než %d.'],
    'lt, soubor' => ['file', 'Lt', ['%d'], 'Pole konec musí mít méně kilobajtů než %d.'],
    'lte, číslo' => ['numeric', 'Lte', ['%d'], 'Pole konec nesmí být větší než %d.'],
]);

it('porovnání s hodnotou i s jiným polem má jeden text', function (array $data, string $rule, string $message) {
    // Laravel dosadí do `:date` datum, nebo jméno pole; do `:value` číslo, velikost vyplněného
    // pole, nebo jméno prázdného pole. Jeden text unese všechno (#378).
    $validator = Validator::make($data, ['end' => $rule], [], ['end' => 'konec', 'start' => 'začátek']);

    expect($validator->errors()->all())->toBe([$message]);
})->with([
    'po datu' => [['end' => '2026-01-01'], 'date|after:2026-01-01', 'Pole konec musí být datum pozdější než 2026-01-01.'],
    'po poli' => [['end' => '2026-01-01', 'start' => '2026-02-01'], 'date|after:start', 'Pole konec musí být datum pozdější než začátek.'],
    'ne dřív než pole' => [['end' => '2026-01-01', 'start' => '2026-02-01'], 'date|after_or_equal:start', 'Pole konec nesmí být datum dřívější než začátek.'],
    'před polem' => [['end' => '2026-03-01', 'start' => '2026-02-01'], 'date|before:start', 'Pole konec musí být datum dřívější než začátek.'],
    'ne později než pole' => [['end' => '2026-03-01', 'start' => '2026-02-01'], 'date|before_or_equal:start', 'Pole konec nesmí být datum pozdější než začátek.'],
    'stejné datum jako pole' => [['end' => '2026-01-01', 'start' => '2026-02-01'], 'date|date_equals:start', 'Pole konec musí být stejné datum jako začátek.'],
    'větší než číslo' => [['end' => 0], 'numeric|gt:0', 'Pole konec musí být větší než 0.'],
    'větší než vyplněné pole' => [['end' => 1, 'start' => 5], 'numeric|gt:start', 'Pole konec musí být větší než 5.'],
    'větší než prázdné pole' => [['end' => 1], 'numeric|gt:start', 'Pole konec musí být větší než začátek.'],
    'méně položek než vyplněné pole' => [['end' => [1, 2, 3], 'start' => [1]], 'array|lt:start', 'Pole konec musí mít méně položek než 1.'],
    'ne méně znaků než prázdné pole' => [['end' => 'ab'], 'string|gte:start', 'Pole konec nesmí mít méně znaků než začátek.'],
    'ne víc položek než prázdné pole' => [['end' => [1]], 'array|lte:start', 'Pole konec nesmí mít víc položek než začátek.'],
]);

it('každé pole, které API přijímá, má české jméno', function () {
    // Validace hledá jména polí v `validation.attributes` po rozbalení tečkou.
    $names = Arr::dot(trans('validation.attributes', [], 'cs'));
    $missing = array_values(array_filter(RequestFields::all(), fn (string $field) => ! is_string($names[$field] ?? null)));

    expect(RequestFields::all())->toContain('phone', 'dic', 'date', 'consents.*.name')
        ->and($missing)->toBe([]);
});
