<?php

use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Druhy vět, druhy hodnot slotu a pravidla nad hodnotou jsou moduly v registrech (ADR 0042,
 * CLAUDE.md). Jádro krystalizace (router, schémata, převod výstupu, stabilizátor) se podle druhu
 * věty ani druhu hodnoty nevětví: nezná jména ani třídy modulů, moduly zná jen service provider,
 * který je registruje. Porozumění řeči dělá model: v kódu krystalizace není regex ani slovník nad
 * přepisem (ADR 0041).
 */
const CRYSTALLIZATION_DIR = 'app/Domain/Crystallization';

/** Složky s moduly v podsložkách; `Rules/<Pole>/` jsou pravidla, která znají pole hodnot. */
const CRYSTALLIZATION_REGISTRIES = ['Sentences', 'Values', 'Rules'];

/**
 * Vzory větvení podle druhu věty (`sentenceKind`, `->name()`) a podle druhu hodnoty (`'kind'`).
 *
 * @return array<string, string>
 */
function crystallizationBranchRules(): array
{
    $sentence = '(sentenceKind|sentence_kind[\'"]\]|->name\(\))';
    $value = '[\'"]kind[\'"]\s*[\])]';

    return [
        'match nebo switch nad druhem věty' => "~(match|switch)\\s*\\([^)]*{$sentence}~",
        'druh věty porovnaný s hodnotou' => "~{$sentence}\\s*[!=]==?\\s*[\'\"]~",
        'hodnota porovnaná s druhem věty' => '~[\'"]\s*[!=]==?\s*\$[a-zA-Z>-]*(sentenceKind|->name\(\))~',
        'funkce nad jménem druhu věty' => '~\b(in_array|array_key_exists|str_starts_with|str_ends_with|str_contains|substr|strn?cmp|strn?casecmp|stri?pos)\s*\(\s*\$[a-zA-Z_>-]*(sentenceKind|->name\(\))~',
        'tabulka podle druhu věty' => "~[\\w\\])]\\s*\\[[^\\]]*{$sentence}~",
        'instanceof modulu' => '~instanceof\s+[A-Za-z]+Sentence\b~',
        'druh hodnoty porovnaný s hodnotou' => "~{$value}\\s*[!=]==?~",
        'hodnota porovnaná s druhem hodnoty' => "~[\'\"]\\s*[!=]==?\\s*[^;&|?]*[\'\"]kind[\'\"]~",
        'match nebo switch nad druhem hodnoty' => '~(match|switch)\s*\([^)]*[\'"]kind[\'"]~',
        'druh hodnoty v pevném seznamu' => '~\bin_array\s*\([^,]*[\'"]kind[\'"][^,]*,\s*\[~',
        'tabulka podle druhu hodnoty' => '~[\w\])]\s*\[[^\]]*[\'"]kind[\'"]\s*\)~',
    ];
}

/**
 * Pravidla větvení, která kód porušuje.
 *
 * @return list<string>
 */
function crystallizationBranches(string $code): array
{
    $code = PhpFiles::withoutComments($code);

    return array_keys(array_filter(crystallizationBranchRules(), fn (string $pattern) => preg_match($pattern, $code) === 1));
}

/**
 * Podsložky registrů, ve kterých je modul (třída s `name()`): jen ty se smí větvit podle sebe.
 * Společný základ (`Sentences/Shared/`) a pravidla nad hodnotou se kontrolují jako jádro.
 *
 * @return list<string>
 */
function crystallizationModuleDirs(): array
{
    $dirs = [];

    foreach (CRYSTALLIZATION_REGISTRIES as $registry) {
        foreach (array_keys(PhpFiles::under(CRYSTALLIZATION_DIR."/{$registry}")) as $path) {
            $class = new ReflectionClass(PhpFiles::classOf($path));

            if (dirname($path, 2) === CRYSTALLIZATION_DIR."/{$registry}" && $class->isInstantiable() && $class->hasMethod('name')) {
                $dirs[] = dirname($path);
            }
        }
    }

    return array_values(array_unique($dirs));
}

test('společný základ druhů vět není modul: větvení v něm hlídá arch test jako v jádře', function () {
    expect(crystallizationModuleDirs())->toContain(CRYSTALLIZATION_DIR.'/Sentences/Invoice', CRYSTALLIZATION_DIR.'/Values/Person')
        ->not->toContain(CRYSTALLIZATION_DIR.'/Sentences/Shared');
});

test('jádro krystalizace nezná jména druhů vět ani druhů hodnot, ta jsou jen v jejich podsložkách', function () {
    $sentences = RegistryModules::names(CRYSTALLIZATION_DIR, ['Sentences']);
    $values = RegistryModules::names(CRYSTALLIZATION_DIR, ['Values']);

    expect($sentences)->toContain('invoice', 'item', 'appointment')
        ->and($values)->toContain('person', 'new_person', 'item', 'free_item', 'number', 'unit', 'price', 'time', 'day', 'appointment_kind', 'text', 'clear')
        ->and(RegistryModules::literalsInCore(CRYSTALLIZATION_DIR, CRYSTALLIZATION_REGISTRIES, [...$sentences, ...$values]))->toBe([]);
});

test('jádro krystalizace neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(CRYSTALLIZATION_DIR, CRYSTALLIZATION_REGISTRIES, ['CrystallizationServiceProvider.php']))->toBe([]);
});

test('jádro krystalizace se nevětví podle druhu věty ani druhu hodnoty', function () {
    $violations = [];

    $modules = crystallizationModuleDirs();

    foreach (PhpFiles::under(CRYSTALLIZATION_DIR) as $path => $code) {
        if (in_array(dirname($path), $modules, true)) {
            continue;
        }

        foreach (crystallizationBranches($code) as $rule) {
            $violations[] = "{$path}: {$rule}";
        }
    }

    expect($violations)->toBe([]);
});

test('vzory větvení chytí větvení podle druhu', function (string $code) {
    expect(crystallizationBranches("<?php {$code}"))->not->toBe([]);
})->with([
    'druh věty porovnaný' => ['if ($kind->name() === \'invoice\') {}'],
    'hodnota porovnaná s druhem věty' => ['if (\'invoice\' === $block->sentenceKind) {}'],
    'match nad druhem věty' => ['return match ($block->sentenceKind) { default => 1 };'],
    'in_array nad druhem věty' => ['if (in_array($kind->name(), self::ROWLESS, true)) {}'],
    'předpona jména druhu věty' => ['if (str_starts_with($kind->name(), \'appoint\')) {}'],
    'tabulka podle části jména' => ['$rules = self::TABLE[substr($kind->name(), 0, 7)];'],
    'tabulka podle druhu věty' => ['$rules = $this->table[$block->sentenceKind];'],
    'instanceof modulu' => ['if ($kind instanceof InvoiceSentence) {}'],
    'smazání podle jména druhu hodnoty' => ['return OutputFields::string($data, \'kind\') === \'clear\' ? null : new SlotValue($data);'],
    'druh hodnoty z pole' => ['if ($value->data[\'kind\'] !== \'person\') {}'],
    'hodnota porovnaná s druhem hodnoty' => ['if (\'clear\' === $data[\'kind\']) {}'],
    'match nad druhem hodnoty' => ['return match ($data[\'kind\']) { \'time\' => 1 };'],
    'druh hodnoty v pevném seznamu' => ['if (in_array($data[\'kind\'], [\'time\', \'day\'], true)) {}'],
    'tabulka podle druhu hodnoty' => ['$rule = self::RULES[OutputFields::string($data, \'kind\')];'],
]);

test('vzory větvení nechají práci přes registr a definici slotů', function (string $code) {
    expect(crystallizationBranches("<?php {$code}"))->toBe([]);
})->with([
    'přepnutí druhu bloku' => ['$block = $block->withSentenceKind($kind->name());'],
    'jméno schématu' => ['return JsonShapes::output(Str::studly($kind->name()).\'Delta\', []);'],
    'modul z registru' => ['$kind = $this->kinds->get($window->delta->sentenceKind);'],
    'druh hodnoty z definice slotu' => ['return in_array($value->data[\'kind\'] ?? null, $this->kindsOf($key) ?? [], true);'],
    'modul hodnoty z registru' => ['return $this->get(OutputFields::string($data, \'kind\'))->value($data);'],
    'schéma hodnoty' => ['return JsonShapes::object([\'kind\' => JsonShapes::oneOf([$name])]);'],
]);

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
