<?php

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use Tests\Support\Assistant\ToolClasses;
use Tests\TestCase;

/*
 * Text karty ve výsledku (#1685, review #1695 L3 a L5): nástroj s `ShowsCardInResult` nesmí být na straně zákazníka
 * (text karty patří řemeslníkovi, ne do rozhovoru se zákazníkem) a nesmí zakládat kartu kostrou `CommandCards`: tam
 * to říká parametr `cardInResult` a rozhraní by tiše nic neudělalo. Nástroj, který kostru volá s `cardInResult: true`
 * (čte se zdroj jeho třídy), nesmí být na straně zákazníka taky.
 *
 * Co kontrola pokrývá: přímé volání kostry s literálem `cardInResult: true` v souboru třídy nástroje. Co ne: obal nebo
 * pomocná třída v jiném souboru (např. `InvoiceCards`) a předání proměnnou. Proti tichému obejití hlídá druhý test, že se
 * `cardInResult:` v `app/Domain/Assistant` objevuje jen jako `cardInResult: true`; jiný tvar test shodí a autor musí
 * pojistku rozšířit.
 */

uses(TestCase::class);

/**
 * Proč nástroj s rozhraním porušuje pravidla; prázdné, když je v pořádku nebo rozhraní nemá. `$class` je třída, jejíž
 * konstruktor se čte (výchozí třída nástroje; test selhání podstrčí nástroj kostry).
 *
 * @param  class-string|null  $class
 * @param  string|null  $source  zdroj třídy nástroje (výchozí: soubor jeho třídy)
 * @return list<string>
 */
function cardInResultViolations(TurnTool $tool, ?string $class = null, ?string $source = null): array
{
    $file = (new ReflectionClass($tool))->getFileName();
    $source ??= is_string($file) && is_file($file) ? (string) file_get_contents($file) : '';
    $viaFrame = str_contains($source, 'cardInResult: true');
    if (! $tool instanceof ShowsCardInResult && ! $viaFrame) {
        return [];
    }
    $customer = array_filter(ToolClasses::CUSTOMER_MODES, fn (AssistantMode $mode) => in_array($mode, $tool->modes(), true)) !== [];
    $parameters = (new ReflectionClass($class ?? $tool))->getConstructor()?->getParameters() ?? [];
    $cards = $tool instanceof ShowsCardInResult && array_filter($parameters, fn (ReflectionParameter $parameter) => (string) $parameter->getType() === CommandCards::class) !== [];

    return array_values(array_filter([$customer ? "{$tool->name()}: strana zákazníka" : null, $cards ? "{$tool->name()}: karta z CommandCards" : null]));
}

test('nástroj s ShowsCardInResult není na straně zákazníka a nezakládá kartu kostrou CommandCards', function () {
    $violations = array_merge(...array_map(cardInResultViolations(...), app(TurnTools::class)->all()));

    expect($violations)->toBe([]);
});

test('cardInResult se předává jen literálem true, jinak by pojistka výše tiše nic nehlídala', function () {
    $others = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Domain/Assistant'))) as $file) {
        if ($file->getExtension() === 'php' && preg_match_all('/(?<!\$)\bcardInResult:\s*+(?!true\b)\S*/', (string) file_get_contents($file->getPathname()), $found)) {
            $others[] = $file->getFilename().': '.implode(', ', $found[0]);
        }
    }

    expect($others)->toBe([]);
});

test('kontrola umí selhat: strana zákazníka i kostra se ohlásí, nástroj bez rozhraní ne', function () {
    $mock = function (string $interface, array $modes): TurnTool {
        $tool = Mockery::mock($interface);
        $tool->allows('name')->andReturn('card_tool');
        $tool->allows('modes')->andReturn($modes);
        assert($tool instanceof TurnTool);

        return $tool;
    };

    expect(cardInResultViolations($mock(ShowsCardInResult::class, [AssistantMode::Tradesman])))->toBe([])
        ->and(cardInResultViolations($mock(ShowsCardInResult::class, [AssistantMode::Customer])))->toBe(['card_tool: strana zákazníka'])
        ->and(cardInResultViolations($mock(ShowsCardInResult::class, [AssistantMode::Phone])))->toBe(['card_tool: strana zákazníka'])
        ->and(cardInResultViolations($mock(ShowsCardInResult::class, [AssistantMode::Tradesman]), ReversePaymentTool::class))->toBe(['card_tool: karta z CommandCards'])
        ->and(cardInResultViolations($mock(TurnTool::class, [AssistantMode::Customer]), ReversePaymentTool::class, 'bez kostry'))->toBe([])
        ->and(cardInResultViolations($mock(TurnTool::class, [AssistantMode::Customer]), ReversePaymentTool::class, '$cards->raise($call, $run, $card, $failed, cardInResult: true);'))->toBe(['card_tool: strana zákazníka'])
        ->and(cardInResultViolations($mock(TurnTool::class, [AssistantMode::Tradesman]), ReversePaymentTool::class, '$cards->raise($call, $run, $card, $failed, cardInResult: true);'))->toBe([]);
});
