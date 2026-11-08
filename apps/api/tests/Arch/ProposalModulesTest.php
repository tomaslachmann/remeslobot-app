<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy návrhů, navazující kroky, odložené příkazy a subjekty jsou moduly v registrech
 * (CLAUDE.md, zakladatel: „ať pak neděláme if else, ale připojujeme moduly“). Jádro návrhů
 * (vznik, odpověď, navazující krok, exekutor) se podle nich nevětví: nezná jejich jména jako
 * hodnoty v kódu ani jejich třídy. Moduly zná jen service provider, který je registruje.
 */
const PROPOSAL_REGISTRIES = ['Types', 'FollowUps', 'Commands', 'Subjects'];

const PROPOSALS_DIR = 'app/Domain/Proposals';

test('jádro návrhů nezná jména modulů, ty jsou jen v jejich podsložkách', function () {
    $names = RegistryModules::names(PROPOSALS_DIR, PROPOSAL_REGISTRIES);

    expect($names)->toContain('notice', 'question', 'approval', 'remind_once', 'offer_cancel', 'customer_reply', 'room')
        ->and(RegistryModules::literalsInCore(PROPOSALS_DIR, PROPOSAL_REGISTRIES, $names))->toBe([]);
});

test('jádro návrhů se nevětví přes match ani switch nad druhem, krokem, příkazem či subjektem', function () {
    $violations = [];

    foreach (PhpFiles::under(PROPOSALS_DIR) as $path => $code) {
        if (preg_match('~(match|switch)\s*\(\s*\$[a-zA-Z]+->(type|follow_up|subject_type)\b~', $code) === 1
            || preg_match('~\$[a-zA-Z]+->(type|follow_up|subject_type)\s*===?\s*[\'"]~', $code) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

/*
 * Obsah otázky (věta, předání) je modul v `Types/Question/Contents/<Obsah>` podle
 * diskriminátoru `kind`. Druh otázky se podle tvaru obsahu nevětví: z obsahu čte jen `kind`
 * a nezná třídy ani jména obsahů. Výjimka je `text`: je to i pole odpovědi `{text}`.
 */
const QUESTION_DIR = 'app/Domain/Proposals/Types/Question';

/**
 * Pravidla větvení jádra otázky podle obsahu: čtení obsahu mimo `kind`, `array_key_exists`
 * či `isset` nad obsahem a porovnání `kind` s hodnotou (i v `match`).
 *
 * @return array<string, string>
 */
function questionBranchRules(): array
{
    return [
        'klíč obsahu' => '~(array_key_exists|isset)\s*\([^;]*payload~',
        'pole obsahu mimo kind' => '~payload\[\s*[\'"](?!kind[\'"])~',
        'kind porovnané vpravo' => '~[\'"]kind[\'"]\s*\]\s*[!=]==?~',
        'kind porovnané vlevo' => '~[!=]==?\s*\$[a-zA-Z]+(?:->[a-zA-Z]+)*\[\s*[\'"]kind~',
        'match nad kind' => '~(match|switch)\s*\([^)]*[\'"]kind[\'"]~',
        'kind přes in_array' => '~in_array\([^;]*[\'"]kind[\'"]~',
    ];
}

test('otázka se nevětví podle obsahu, obsah je modul v registru podle kind', function () {
    $names = RegistryModules::names(QUESTION_DIR, ['Contents']);
    $branches = [];

    foreach (PhpFiles::under(QUESTION_DIR) as $path => $code) {
        $matched = array_filter(questionBranchRules(), fn (string $rule) => preg_match($rule, $code) === 1);

        if (! str_contains($path, '/Contents/') && $matched !== []) {
            $branches[] = $path.': '.implode(', ', array_keys($matched));
        }
    }

    expect($names)->toContain('text', 'handoff')
        ->and(RegistryModules::literalsInCore(QUESTION_DIR, ['Contents'], array_values(array_diff($names, ['text']))))->toBe([])
        ->and($branches)->toBe([]);
});

test('test větvení otázky umí selhat i na porovnání kind s literálem, který je jinak povolený', function (string $code) {
    expect(array_filter(questionBranchRules(), fn (string $rule) => preg_match($rule, $code) === 1))->not->toBe([]);
})->with([
    'kind vpravo' => ['if ($payload[\'kind\'] === \'text\') {}'],
    'kind vlevo' => ['if (\'text\' === $proposal->payload[\'kind\']) {}'],
    'match' => ['return match ($payload[\'kind\']) { default => 1 };'],
    'in_array' => ['in_array($payload[\'kind\'], [\'text\'], true);'],
    'klíč obsahu' => ['if (array_key_exists(\'handoff\', $payload)) {}'],
]);

/*
 * Seznam polí obsahu návrhu je jen ve schématu modulu (#558): validace ho bere přes
 * `PayloadSchema::only`, takže pole, které kontrakt nezná, validace nepustí. Ruční
 * `PayloadFields::only` smí v druzích návrhů jen nad odpovědí (`$answer`), která schéma obsahu nemá.
 */
const PAYLOAD_FIELD_LIST = '~PayloadFields::only\(\s*\$(?!answer\b)[a-zA-Z]+~';

test('obsah návrhu bere seznam polí ze schématu modulu, ruční seznam je jen u odpovědi', function () {
    $violations = [];

    foreach (PhpFiles::under(PROPOSALS_DIR.'/Types') as $path => $code) {
        if (! str_ends_with($path, '/PayloadSchema.php') && preg_match(PAYLOAD_FIELD_LIST, PhpFiles::withoutComments($code)) === 1) {
            $violations[] = $path;
        }
    }

    expect($violations)->toBe([]);
});

test('pravidlo seznamu polí chytí ruční seznam obsahu i s nepovinným polem, odpověď ne', function () {
    expect(preg_match(PAYLOAD_FIELD_LIST, "PayloadFields::only(\$payload, ['kind', 'text'], ['options', 'hint'], \$code);"))->toBe(1)
        ->and(preg_match(PAYLOAD_FIELD_LIST, "PayloadFields::only( \$tool, ['reply_seq'], [], \$code);"))->toBe(1)
        ->and(preg_match(PAYLOAD_FIELD_LIST, "PayloadFields::only(\$answer, ['decision'], [], 'invalid_answer');"))->toBe(0)
        ->and(preg_match(PAYLOAD_FIELD_LIST, "PayloadFields::only(\$answers, ['decision'], [], 'invalid_answer');"))->toBe(1);
});
