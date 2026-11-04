<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy vět a druhy hodnot slotu jsou moduly v registrech (ADR 0042, CLAUDE.md). Jádro
 * krystalizace (router, schémata, převod výstupu, stabilizátor) se podle druhu věty nevětví:
 * nezná jména ani třídy modulů, moduly zná jen service provider, který je registruje.
 * Porozumění řeči dělá model: v kódu krystalizace není regex ani slovník nad přepisem (ADR 0041).
 */
const CRYSTALLIZATION_DIR = 'app/Domain/Crystallization';

const CRYSTALLIZATION_REGISTRIES = ['Sentences', 'Values'];

test('jádro krystalizace nezná jména druhů vět, ta jsou jen v jejich podsložkách', function () {
    $names = RegistryModules::names(CRYSTALLIZATION_DIR, ['Sentences']);

    expect($names)->toContain('invoice', 'item', 'appointment')
        ->and(RegistryModules::literalsInCore(CRYSTALLIZATION_DIR, CRYSTALLIZATION_REGISTRIES, $names))->toBe([]);
});

test('jádro krystalizace neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(CRYSTALLIZATION_DIR, CRYSTALLIZATION_REGISTRIES, ['CrystallizationServiceProvider.php']))->toBe([]);
});

test('jádro krystalizace se nevětví podle druhu věty (if, match, switch)', function () {
    $rules = [
        'match nebo switch nad druhem' => '~(match|switch)\s*\([^)]*(sentenceKind|sentence_kind|->name\(\))~',
        'druh porovnaný s hodnotou' => '~(sentenceKind|sentence_kind[\'"]\]|->name\(\))\s*[!=]==?\s*[\'"]~',
        'hodnota porovnaná s druhem' => '~[\'"]\s*[!=]==?\s*\$[a-zA-Z>-]*(sentenceKind|->name\(\))~',
        'in_array nad druhem' => '~in_array\s*\(\s*\$[a-zA-Z>-]*(sentenceKind|->name\(\))~',
        'instanceof modulu' => '~instanceof\s+[A-Za-z]+Sentence\b~',
    ];
    $violations = [];

    foreach (PhpFiles::under(CRYSTALLIZATION_DIR) as $path => $code) {
        if (preg_match('~/Sentences/[^/]+/~', $path) === 1) {
            continue;
        }

        foreach ($rules as $rule => $pattern) {
            if (preg_match($pattern, PhpFiles::withoutComments($code)) === 1) {
                $violations[] = "{$path}: {$rule}";
            }
        }
    }

    expect($violations)->toBe([]);
});

test('každý druh věty a druh hodnoty má vlastní podsložku', function () {
    $loose = [];

    foreach (CRYSTALLIZATION_REGISTRIES as $registry) {
        foreach (array_keys(PhpFiles::under(CRYSTALLIZATION_DIR."/{$registry}")) as $path) {
            $class = new ReflectionClass(PhpFiles::classOf($path));
            $direct = dirname($path) === CRYSTALLIZATION_DIR."/{$registry}";

            if ($direct && $class->isInstantiable() && $class->hasMethod('name')) {
                $loose[] = $path;
            }
        }
    }

    expect($loose)->toBe([]);
});

test('v kódu krystalizace není regex ani slovník nad přepisem', function () {
    $forbidden = '~\b(preg_[a-z_]+|mb_ereg[a-z_]*|mb_split|fnmatch|similar_text|levenshtein|soundex|metaphone|str_word_count|stri?pos|stri?str|str_contains|str_ireplace|ucwords|mb_strtolower|strtolower)\s*\(~';
    $violations = [];

    foreach (PhpFiles::under(CRYSTALLIZATION_DIR) as $path => $code) {
        if (preg_match_all($forbidden, PhpFiles::withoutComments($code), $found) > 0) {
            $violations[] = $path.': '.implode(', ', array_unique($found[1]));
        }
    }

    // RowSlot hledá oddělovač ve strukturovaném klíči slotu (`rows[r1].quantity`), ne v přepisu.
    expect($violations)->toBe(['app/Domain/Crystallization/Rows/RowSlot.php: strpos']);
});

test('text segmentu přepisu čte jen segment sám, a jen aby spočítal znaky', function () {
    $readers = [];

    // Text (segmentu i otázky) se v krystalizaci čte jen jako vlastní vlastnost (`$this->text`).
    foreach (PhpFiles::under(CRYSTALLIZATION_DIR) as $path => $code) {
        if (preg_match('~(?<!\$this)\??->text\b~', PhpFiles::withoutComments($code)) === 1) {
            $readers[] = $path;
        }
    }

    expect($readers)->toBe([]);
});
