<?php

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\ActsInternally;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGrantedRisk;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Assistant\Tools\WriteCustomer\InitiatedText;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Arch\PhpFiles;

/*
 * Oblast akce je statická deklarace na typu (#1613, zúžení 5. 12. 2026): typ implementuje značku oblasti, kterou čte
 * registr oblastí. Seznam oblastí je jeden, moduly oblastí šablon.
 */

/**
 * Moduly oblastí akcí z kódu (bez kontejneru: architektonický test aplikaci nespouští).
 *
 * @return list<ActionArea>
 */
function actionAreaModules(): array
{
    /** @var list<ActionArea>|null $found */
    static $found = null;
    if ($found !== null) {
        return $found;
    }
    $found = [];
    foreach (PhpFiles::classesUnder('app') as $class) {
        if (! class_exists($class)) {
            continue;
        }
        $reflection = new ReflectionClass($class);
        $module = $reflection->isInstantiable() ? $reflection->newInstanceWithoutConstructor() : null;
        if ($module instanceof ActionArea) {
            $found[] = $module;
        }
    }

    return $found;
}

/**
 * Oblasti, které typ deklaruje.
 *
 * @return list<string>
 */
function declaredActionAreas(string $type): array
{
    return array_values(array_map(fn (ActionArea $area) => $area->name(), array_filter(
        actionAreaModules(),
        fn (ActionArea $area) => array_filter($area->markers(), fn (string $marker) => is_a($type, $marker, true)) !== [],
    )));
}

test('jeden seznam oblastí: každá oblast akcí je oblast šablon', function () {
    $modules = actionAreaModules();

    expect(array_map(fn (ActionArea $area) => $area->name(), $modules))->toEqualCanonicalizing(['appointments', 'money', 'invoice_facts', 'messages', 'message_receipts', 'accountant_pack', 'quote_follow_ups', 'papers'])
        ->and(array_values(array_filter($modules, fn (ActionArea $area) => ! $area instanceof TemplateArea)))->toBe([]);
});

/**
 * Typy z kódu, které oblast deklarují: akce, ale i cokoli jiného, co může dojít do `RiskPolicy` (třída nástroje, druh
 * tvrzení, oblast šablony z `CallRiskTypes`). Značky oblastí samy mezi nimi nejsou.
 *
 * @return list<string>
 */
function typesWithActionArea(): array
{
    $markers = array_merge(...array_map(fn (ActionArea $area) => $area->markers(), actionAreaModules()));
    $types = array_filter(PhpFiles::classesUnder('app'), fn (string $type) => (class_exists($type) || interface_exists($type)) && ! in_array($type, $markers, true));

    return array_values(array_filter($types, fn (string $type) => declaredActionAreas($type) !== []));
}

// Výjimkou je tvrzení o vystavené faktuře ve vlastní oblasti `invoice_facts`: zakladatel 11. 12. 2026 (#1930): „Vlastní úzká
// dohoda o fakturách (Doporučeno)“. A vlastní text, který Bára zákazníkovi zahajuje sama, v oblasti zpráv (#2023;
// zakladatel 5. 12. 2026: „kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“). Položky faktury
// (`invoice_lines`) jsou totéž sdělení o faktuře: zakladatel 17. 12. 2026 (#635): „Kontrolované sdělení o faktuře umí říct i položky“.
test('značku oblasti nese jen akce nad daty firmy, tvrzení o faktuře a zahajovaný vlastní text: nástroj, jiné tvrzení ani šablona oblast nedostanou', function () {
    $withArea = typesWithActionArea();

    expect($withArea)->not->toBe([])
        ->and(array_values(array_diff($withArea, ActionTypes::company())))->toEqualCanonicalizing([InvoiceClaim::class, InvoiceLinesClaim::class, InitiatedText::class]);
});

// #2537: povolení oblasti dostane jen akce, která dohodám řekne, čeho se týká (`RiskPolicy::decideAction()`); bez toho by
// ji žádná dohoda nepustila.
test('každá akce s oblastí říká dohodám sama, čeho se týká', function () {
    $actions = array_values(array_intersect(typesWithActionArea(), ActionTypes::company()));

    expect($actions)->not->toBe([])
        ->and(array_values(array_filter($actions, fn (string $type) => ! is_a($type, HasTargets::class, true))))->toBe([]);
});

// Přehled dohod v Šuplíku podle toho pozná, jestli povolení ve střetu se zákazem zpráv ještě něco pustí (#2470).
test('značka oblasti říká „nic neposílá“ právě tehdy, když ji nesou akce bez zprávy ven', function () {
    $actions = array_values(array_intersect(typesWithActionArea(), ActionTypes::company()));
    $effect = function (string $type): ?Effect {
        $action = (new ReflectionClass($type))->newInstanceWithoutConstructor();

        return $action instanceof HasTargets ? $action->effect() : null;
    };

    expect(array_values(array_filter($actions, fn (string $type): bool => is_a($type, ActsInternally::class, true) !== ($effect($type) === Effect::Internal))))->toBe([]);
});

test('typ s oblastí se ptá na povolení: má třídu confirm_until_granted nebo request_until_granted (i přes podpis zařízení)', function () {
    $markers = [...(new ConfirmUntilGrantedRisk)->markers(), ...(new RequestUntilGrantedRisk)->markers()];
    $asking = fn (string $type): bool => array_filter($markers, fn (string $marker) => is_a($type, $marker, true)) !== [];

    expect(array_values(array_filter(typesWithActionArea(), fn (string $type) => ! $asking($type))))->toBe([]);
});

test('žádný typ v kódu nedeklaruje víc oblastí (registr by na něm skončil výjimkou)', function () {
    expect(array_values(array_filter(typesWithActionArea(), fn (string $type) => count(declaredActionAreas($type)) > 1)))->toBe([]);
});

/**
 * Akce na povolení: typ, který deklaruje třídu `confirm_until_granted` nebo `request_until_granted` (značky čte z modulů
 * tříd rizika, i podpis zařízení).
 *
 * @return list<string>
 */
function actionsUntilGranted(): array
{
    $markers = [...(new ConfirmUntilGrantedRisk)->markers(), ...(new RequestUntilGrantedRisk)->markers()];

    return array_values(array_filter(ActionTypes::company(), fn (string $type) => array_filter($markers, fn (string $marker) => is_a($type, $marker, true)) !== []));
}

// #1613: povolení oblasti pustí jen to, co typ výslovně řekne; zapomenutá deklarace neprojde.
test('každá akce na povolení deklaruje právě jedno: oblast, nebo výslovně „bez oblasti“', function () {
    $undeclared = [];
    $both = [];
    foreach (actionsUntilGranted() as $type) {
        $declared = count(declaredActionAreas($type)) + (is_a($type, WithoutArea::class, true) ? 1 : 0);
        if ($declared === 0) {
            $undeclared[] = $type;
        } elseif ($declared > 1) {
            $both[] = $type;
        }
    }

    expect(actionsUntilGranted())->not->toBe([])
        ->and($undeclared)->toBe([])
        ->and($both)->toBe([]);
});

test('značku „bez oblasti“ nese jen akce na povolení', function () {
    $marked = array_filter(PhpFiles::classesUnder('app'), fn (string $type) => (class_exists($type) || interface_exists($type)) && $type !== WithoutArea::class && is_a($type, WithoutArea::class, true));

    expect(array_values(array_diff($marked, actionsUntilGranted())))->toBe([]);
});
