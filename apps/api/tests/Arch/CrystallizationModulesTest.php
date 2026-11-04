<?php

use App\Domain\Crystallization\CrystallizationServiceProvider;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Values\ValueKinds;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;
use Tests\TestCase;

/*
 * Druhy vět, druhy hodnot slotu a pravidla nad hodnotou jsou moduly v registrech (ADR 0042,
 * CLAUDE.md). Jádro krystalizace (router, schémata, převod výstupu, stabilizátor) se podle druhu
 * věty ani druhu hodnoty nevětví: nezná jména ani třídy modulů, moduly zná jen service provider,
 * který je registruje. Porozumění řeči dělá model: v kódu krystalizace není regex ani slovník nad
 * přepisem (ADR 0041).
 */
uses(TestCase::class);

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
    // `'kind']` nebo `'kind')`, případně v závorce s `??` (`($data['kind'] ?? null) === …`).
    $value = '[\'"]kind[\'"]\s*[\])](\s*\?\?[^)]*\))?';

    return [
        'match nebo switch nad druhem věty' => "~(match|switch)\\s*\\([^)]*{$sentence}~",
        'druh věty porovnaný s hodnotou' => "~{$sentence}\\s*[!=]==?\\s*[\'\"]~",
        'hodnota porovnaná s druhem věty' => '~[\'"]\s*[!=]==?\s*\$[a-zA-Z>-]*(sentenceKind|->name\(\))~',
        'funkce nad jménem druhu věty' => '~\b(in_array|array_key_exists|str_starts_with|str_ends_with|str_contains|substr|strn?cmp|strn?casecmp|stri?pos)\s*\(\s*\$[a-zA-Z_>-]*(sentenceKind|->name\(\))~',
        'tabulka podle druhu věty' => "~[\\w\\])]\\s*\\[[^\\]]*{$sentence}~",
        'instanceof modulu' => '~instanceof\s+[A-Za-z]+Sentence\b~',
        'druh hodnoty porovnaný s hodnotou' => "~{$value}\\s*[!=]==?~",
        'hodnota porovnaná s druhem hodnoty' => "~[\'\"]\\s*[!=]==?\\s*[^;&|?]*[\'\"]kind[\'\"]~",
        'funkce nad druhem hodnoty' => '~\b(str_starts_with|str_ends_with|str_contains|substr|strn?cmp|strn?casecmp|stri?pos|strstr)\s*\([^,;]*[\'"]kind[\'"]~',
        'match nebo switch nad druhem hodnoty' => '~(match|switch)\s*\([^)]*[\'"]kind[\'"]~',
        'druh hodnoty v pevném seznamu' => '~\bin_array\s*\([^,]*[\'"]kind[\'"][^,]*,\s*\[~',
        'tabulka podle druhu hodnoty' => '~[\w\])]\s*\[[^\]]*[\'"]kind[\'"]\s*\)~',
        'tabulka podle druhu hodnoty z pole' => '~\[([^\[\]]|\[[^\[\]]*\])*\[\s*[\'"]kind[\'"]\s*\](\s*\?\?[^\]]*)?\s*\]~',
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
 * Třídy modulů: jen druhy vět a druhy hodnot registrované pod `SENTENCE_KINDS` a `VALUE_KINDS`.
 * Všechno ostatní, i třída s rozhraním modulu mimo registr, pomocné třídy v podsložce modulu,
 * společný základ a pravidla nad hodnotou, je jádro.
 *
 * @return list<class-string>
 */
function crystallizationModules(): array
{
    $registered = [
        ...app()->tagged(CrystallizationServiceProvider::SENTENCE_KINDS),
        ...app()->tagged(CrystallizationServiceProvider::VALUE_KINDS),
    ];

    return array_map(fn (object $module) => $module::class, $registered);
}

function crystallizationIsModule(string $path): bool
{
    return in_array(PhpFiles::classOf($path), crystallizationModules(), true);
}

/**
 * Pole hodnot a řádků, která se jmenují stejně jako druh hodnoty nebo druh věty (`day`, `time`,
 * `item`…). V těchto souborech je jméno povolené jen jako klíč strukturovaných dat (`['day']`,
 * `'day' =>`); porovnání s ním nebo jiný výskyt test dál chytí, stejně jako větvení.
 *
 * @var array<string, list<string>>
 */
const CRYSTALLIZATION_FIELD_NAMES = [
    'app/Domain/Crystallization/Rules/Time/AppointmentTime.php' => ['day', 'time'],
    'app/Domain/Crystallization/Rules/Time/NightTimeRule.php' => ['time'],
    'app/Domain/Crystallization/Sentences/Shared/SharedSlots.php' => ['item', 'unit', 'price'],
];

/**
 * Porušení v souborech jádra (cesta => kód): větvení podle druhu a jména druhů vět či hodnot.
 *
 * @param  array<string, string>  $files
 * @return list<string> `soubor: pravidlo` nebo `soubor: jméno`
 */
function crystallizationCoreViolations(array $files): array
{
    $core = array_filter($files, fn (string $path) => ! crystallizationIsModule($path), ARRAY_FILTER_USE_KEY);
    $violations = [];

    foreach ($core as $path => $code) {
        foreach (crystallizationBranches($code) as $rule) {
            $violations[] = "{$path}: {$rule}";
        }
    }

    $names = array_values(array_unique([...app(SentenceKinds::class)->names(), ...app(ValueKinds::class)->names()]));

    return [...$violations, ...RegistryModules::literalsIn($core, $names, CRYSTALLIZATION_FIELD_NAMES)];
}

test('moduly jsou jen registrované druhy vět a hodnot; rozhraní bez registrace modul nedělá', function () {
    expect(crystallizationIsModule(CRYSTALLIZATION_DIR.'/Sentences/Invoice/InvoiceSentence.php'))->toBeTrue()
        ->and(crystallizationIsModule(CRYSTALLIZATION_DIR.'/Values/Person/PersonValue.php'))->toBeTrue()
        ->and(crystallizationIsModule(CRYSTALLIZATION_DIR.'/Sentences/Shared/RuledSentence.php'))->toBeFalse()
        ->and(crystallizationIsModule(CRYSTALLIZATION_DIR.'/Rules/Time/AppointmentTime.php'))->toBeFalse()
        // Implementuje SentenceKind, ale registrovaná není.
        ->and(crystallizationIsModule('tests/Support/Crystallization/FakeSentenceKind.php'))->toBeFalse();
});

test('jádro krystalizace se nevětví podle druhu a nezná jména druhů vět ani druhů hodnot', function () {
    expect(app(SentenceKinds::class)->names())->toBe(['invoice', 'item', 'appointment'])
        ->and(app(ValueKinds::class)->names())->toContain('person', 'new_person', 'item', 'free_item', 'number', 'unit', 'price', 'time', 'day', 'appointment_kind', 'text', 'clear')
        ->and(crystallizationCoreViolations(PhpFiles::under(CRYSTALLIZATION_DIR)))->toBe([]);
});

test('pomocná třída s name() mimo registr modulem není a větvení v ní test chytí', function () {
    $probe = <<<'PHP'
        <?php
        namespace App\Domain\Crystallization\Sentences\Common;
        final class KindSwitch
        {
            public function name(): string { return 'switch'; }
            public function rows(\App\Domain\Crystallization\Sentences\SentenceKind $kind): bool
            {
                if ($kind->name() === 'invoice') { return true; }
                return false;
            }
        }
        PHP;

    expect(crystallizationCoreViolations([CRYSTALLIZATION_DIR.'/Sentences/Common/KindSwitch.php' => $probe]))->toBe([
        CRYSTALLIZATION_DIR.'/Sentences/Common/KindSwitch.php: druh věty porovnaný s hodnotou',
        CRYSTALLIZATION_DIR.'/Sentences/Common/KindSwitch.php: invoice',
    ]);
});

test('jméno pole s výjimkou smí jen na pozici klíče; porovnání s ním test chytí', function () {
    $path = 'app/Domain/Crystallization/Rules/Time/AppointmentTime.php';
    $keys = "<?php \$day = \$value->data['day'] ?? null; \$value = new SlotValue([\"day\" => \$day]);";
    $compared = $keys." if ((\$value->data['kind'] ?? null) === 'day') { return true; }";

    expect(crystallizationCoreViolations([$path => $keys]))->toBe([])
        ->and(crystallizationCoreViolations([$path => $compared]))->toBe([
            "{$path}: druh hodnoty porovnaný s hodnotou",
            "{$path}: day",
        ]);
});

test('jádro krystalizace neodkazuje na třídy modulů, jen na jejich rozhraní a registry', function () {
    expect(RegistryModules::moduleClassesInCore(CRYSTALLIZATION_DIR, CRYSTALLIZATION_REGISTRIES, ['CrystallizationServiceProvider.php']))->toBe([]);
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
    'F1: druh hodnoty přes ?? porovnaný' => ['if (($value->data[\'kind\'] ?? null) === \'day\') { return true; }'],
    'F2: neznámé jméno druhu přes ??' => ['if (($value->data[\'kind\'] ?? null) === \'zzz\') {}'],
    'F3: jméno porovnané s druhem přes ??' => ['if (\'time\' === ($value->data[\'kind\'] ?? null)) {}'],
    'F6: tabulka indexovaná druhem z pole' => ['return [\'day\' => 1, \'time\' => 2][$value->data[\'kind\']];'],
    'F8: tabulka indexovaná druhem přes ??' => ['$skip = $this->skip[$change->value?->data[\'kind\'] ?? \'\'];'],
    'F8: tabulka indexovaná druhem s vnořeným indexem' => ['$skip = $this->skip[$window->delta->changes[0]->value?->data[\'kind\'] ?? \'\'] ?? null;'],
    'F4: předpona druhu hodnoty' => ['$new = str_starts_with($change->value?->data[\'kind\'] ?? \'\', \'new_\');'],
]);

test('vzory větvení nechají práci přes registr a definici slotů', function (string $code) {
    expect(crystallizationBranches("<?php {$code}"))->toBe([]);
})->with([
    'přepnutí druhu bloku' => ['$block = $block->withSentenceKind($kind->name());'],
    'jméno schématu' => ['return JsonShapes::output(Str::studly($kind->name()).\'Delta\', []);'],
    'modul z registru' => ['$kind = $this->kinds->get($window->delta->sentenceKind);'],
    'druh hodnoty z definice slotu' => ['return in_array($value->data[\'kind\'] ?? null, $this->kindsOf($key) ?? [], true);'],
    'holý druh hodnoty z pole' => ['$kind = $data[\'kind\'];'],
    'modul hodnoty z registru' => ['return $this->get(OutputFields::string($data, \'kind\'))->value($data);'],
    'schéma hodnoty' => ['return StrictSchema::object([\'kind\' => JsonShapes::oneOf([$name])]);'],
]);

test('každý druh věty a druh hodnoty má vlastní podsložku', function () {
    $loose = [];

    foreach (CRYSTALLIZATION_REGISTRIES as $registry) {
        foreach (array_keys(PhpFiles::under(CRYSTALLIZATION_DIR."/{$registry}")) as $path) {
            if (dirname($path) === CRYSTALLIZATION_DIR."/{$registry}" && crystallizationIsModule($path)) {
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
