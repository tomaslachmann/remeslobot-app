<?php

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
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

    expect(array_map(fn (ActionArea $area) => $area->name(), $modules))->toEqualCanonicalizing(['appointments', 'money', 'messages'])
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

test('značku oblasti nese jen akce nad daty firmy: nástroj, tvrzení ani šablona oblast nedostanou', function () {
    $withArea = typesWithActionArea();

    expect($withArea)->not->toBe([])
        ->and(array_values(array_diff($withArea, ActionTypes::company())))->toBe([]);
});

test('typ s oblastí se ptá na povolení: má ConfirmUntilGranted nebo RequestUntilGranted', function () {
    $asking = fn (string $type): bool => is_a($type, ConfirmUntilGranted::class, true) || is_a($type, RequestUntilGranted::class, true);

    expect(array_values(array_filter(typesWithActionArea(), fn (string $type) => ! $asking($type))))->toBe([]);
});

test('žádný typ v kódu nedeklaruje víc oblastí (registr by na něm skončil výjimkou)', function () {
    expect(array_values(array_filter(typesWithActionArea(), fn (string $type) => count(declaredActionAreas($type)) > 1)))->toBe([]);
});
