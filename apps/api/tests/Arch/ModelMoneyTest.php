<?php

use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Crystallization\Values\ValueKind;
use App\Domain\Crystallization\Values\ValueKinds;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Types\PayloadForModel;
use App\Domain\Units\Money\MoneyInput;
use Tests\Support\Arch\PhpFiles;
use Tests\TestCase;

/*
 * Model nedostává holé haléře (#2059): částku čte ve tvaru k vyslovení (`SpokenAmount`) a do nástroje ji posílá
 * jako číslo v téže jednotce (`MoneyInput`). Hlídají to dvě strany:
 * - výstup: klíč `*_hellers` v aplikaci je znamení, že číslo v haléřích jde modelu (API mobilu haléře nese pod jmény
 *   bez přípony). Haléře pod neutrálním jménem (`amount`, `totals`) ani pokyny v `.md` tenhle test nechytí;
 * - vstup: číselné pole schématu nástroje, jehož popis mluví o haléřích nebo nejmenší jednotce měny, je stará
 *   jednotka. Je to kontrola našich vlastních popisů, ne rozbor češtiny (ADR 0041).
 * Vstup příkazu čekající karty je uložený v haléřích, protože se podle něj příkaz provede; pro model ho skládá příkaz
 * sám ({@see PayloadForModel}).
 */

uses(TestCase::class);

/** Kde klíč `*_hellers` ještě zbývá, a proč. Seznam se jen zkracuje. */
const HELLER_KEY_EXCEPTIONS = [
    'app/Domain/Drawer/Records/Invoices/InvoicesRecordKind.php' => 'Část `app` záznamu faktury (#2066) je `AppOnly`: čtení pro model ji vynechá (`AppOnly::strip`), haléře kreslí jen aplikace',
    'app/Domain/Drawer/Records/Quotes/QuoteVersions.php' => 'Část `app` verze nabídky (#1535) je `AppOnly`: čtení pro model ji vynechá (`AppOnly::strip`), haléře kreslí jen aplikace',
];

/** Nástroje, které mají vstup s částkou ještě ve staré jednotce, a jejich pole. Seznam se jen zkracuje. */
const OLD_UNIT_TOOL_FIELDS = [
];

/** Příkazy karet, které s penězi pracují, ale jejich vstup, který model čte v `payload.command.input`, částku nenese, a proč. */
const COMMANDS_WITHOUT_MONEY_INPUT = [
    'confirm_price_list_item' => 'vstup nese položku, verzi a sazbu DPH kódem; cenu čte text karty z ceníku',
    'confirm_price_list_items' => 'vstup nese fotku, položky s verzí a kódem sazby a základ ceny kódem; ceny čte text karty z ceníku',
    'discount_quote' => 'vnitřní příkaz volby předání: vzniká až z odpovědi, v obsahu karty ke schválení nikdy není',
    'retire_price_list_item' => 'vstup nese jen položku a verzi; cenu čte text karty z ceníku',
    'reverse_payment' => 'vstup nese jen ID platby; částku čte text karty z platby',
    'withdraw_quote' => 'vstup nese jen nabídku a verzi; částku čte text karty z nabídky',
];

/** Kód příkazu, který pracuje s částkou: znění pro člověka, náhled dokladu nebo pole vstupu s částkou či setinami procenta. */
const COMMAND_MONEY = '/SpokenAmount|spokenPrice|spokenUnitPrice|spokenPayable|DocumentCardPreview|[\'"](amount|payable|unit_price|[a-z_]+_bp)[\'"]/';

/** Popis pole, který mluví o staré jednotce částky; věta {@see MoneyInput::UNIT} s protipříkladem („nikdy ne v haléřích“) se nepočítá. */
const OLD_MONEY_UNIT = '/haléř|nejmenší jednot/iu';

/**
 * Cesty číselných polí schématu (i seznamu čísel), jejichž popis mluví o staré jednotce.
 *
 * @param  array<array-key, mixed>  $schema
 * @return list<string>
 */
function oldMoneyUnitFields(array $schema, string $path = ''): array
{
    $found = [];
    foreach ($schema['properties'] ?? [] as $name => $field) {
        if (! is_array($field)) {
            continue;
        }
        $at = $path === '' ? (string) $name : "{$path}.{$name}";
        $types = array_merge((array) ($field['type'] ?? []), (array) ($field['items']['type'] ?? []));
        if (array_intersect($types, ['integer', 'number']) !== [] && preg_match(OLD_MONEY_UNIT, str_replace(MoneyInput::UNIT, '', (string) ($field['description'] ?? ''))) === 1) {
            $found[] = $at;
        }
        $found = [...$found, ...oldMoneyUnitFields($field, $at), ...oldMoneyUnitFields(is_array($field['items'] ?? null) ? $field['items'] : [], $at)];
    }

    return $found;
}

test('klíč *_hellers v aplikaci zůstal jen na místech ze seznamu', function () {
    $found = [];
    foreach (PhpFiles::under('app') as $path => $code) {
        // HTTP odpovědi API pro mobil model nikdy nedostane; haléře tam podle #2059 zůstávají.
        if (str_starts_with($path, 'app/Http/Resources/')) {
            continue;
        }
        if (preg_match_all('/[\'"]([a-z_]+_hellers)[\'"]/', PhpFiles::withoutComments($code), $keys) > 0) {
            $found[$path] = array_values(array_unique($keys[1]));
        }
    }

    expect(array_keys($found))->toEqualCanonicalizing(array_keys(HELLER_KEY_EXCEPTIONS));
});

test('vstup nástroje s částkou ve staré jednotce (haléře) zůstal jen u nástrojů ze seznamu', function () {
    $found = [];
    foreach (app(TurnTools::class)->all() as $tool) {
        /** @var TurnTool $tool */
        $fields = oldMoneyUnitFields(json_decode($tool->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR));
        if ($fields !== []) {
            $found[$tool->name()] = $fields;
        }
    }
    ksort($found);
    $expected = OLD_UNIT_TOOL_FIELDS;
    ksort($expected);

    expect($found)->toBe($expected);
});

test('hodnota výstupu diktátu nemá částku ve staré jednotce (haléře)', function () {
    $found = [];
    foreach (app(ValueKinds::class)->all() as $kind) {
        /** @var ValueKind $kind */
        $fields = oldMoneyUnitFields(['properties' => $kind->properties()]);
        if ($fields !== []) {
            $found[$kind->name()] = $fields;
        }
    }

    expect($found)->toBe([]);
});

test('příkaz karty, který pracuje s penězi, říká, jak jeho vstup uvidí model, nebo má výjimku s důvodem', function () {
    $raw = [];
    foreach (app(DeferredCommands::class)->all() as $command) {
        /** @var DeferredCommand $command */
        $code = PhpFiles::withoutComments((string) file_get_contents((string) new ReflectionClass($command)->getFileName()));
        if (preg_match(COMMAND_MONEY, $code) === 1 && ! $command instanceof PayloadForModel) {
            $raw[] = $command->name();
        }
    }

    expect($raw)->toEqualCanonicalizing(array_keys(COMMANDS_WITHOUT_MONEY_INPUT));
});

test('kontrola staré jednotky umí selhat: číslo s haléři v popisu najde i ve vnořené položce', function () {
    $schema = ['type' => 'object', 'properties' => [
        'price' => ['type' => 'integer', 'description' => 'Cena v haléřích (100 Kč = 10000).'],
        'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['total' => ['type' => ['integer', 'null'], 'description' => 'Celkem v nejmenší jednotce měny.']]]],
        'name' => ['type' => 'string', 'description' => 'Název, ne v haléřích.'],
        'ok' => MoneyInput::schema('Cena za jednotku.'),
    ]];

    expect(oldMoneyUnitFields($schema))->toBe(['price', 'lines.total']);
});
