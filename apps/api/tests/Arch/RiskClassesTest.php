<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\UserAction;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

/*
 * Odvozená třída rizika (#212, ADR 0041): třída je statická deklarace na typu akce (značka
 * třídy, nebo odvození z typu jako `RequiresSignature`), nikdy argument modelu. Třídy jsou
 * moduly v `Actions/Risk/<Třída>`; jádro akcí se podle třídy nevětví.
 */
const RISK_DIR = 'app/Domain/Actions';

/**
 * Moduly tříd rizika z jejich podsložek (bez kontejneru: architektonický test aplikaci nespouští).
 *
 * @return list<RiskClass>
 */
function riskClassModules(): array
{
    $modules = [];

    foreach (array_keys(PhpFiles::under(RISK_DIR.'/Risk')) as $path) {
        $class = new ReflectionClass(PhpFiles::classOf($path));

        if ($class->isInstantiable() && $class->implementsInterface(RiskClass::class)) {
            $modules[] = $class->newInstance();
        }
    }

    return $modules;
}

test('odvozená třída rizika: každý typ akce nad daty firmy deklaruje aspoň jednu třídu', function () {
    $modules = riskClassModules();
    $undeclared = [];

    foreach (PhpFiles::classesUnder('app') as $type) {
        if (! class_exists($type) || ! is_subclass_of($type, Action::class) || is_subclass_of($type, UserAction::class)
            || ! (new ReflectionClass($type))->isInstantiable()) {
            continue;
        }
        $claimed = array_filter($modules, fn (RiskClass $module) => array_filter($module->markers(), fn (string $marker) => is_a($type, $marker, true)) !== []);

        if ($claimed === []) {
            $undeclared[] = $type;
        }
    }

    expect(array_map(fn (RiskClass $module) => $module->name(), $modules))->toEqualCanonicalizing(['free', 'confirm_until_granted', 'always_confirm', 'customer_never'])
        ->and($undeclared)->toBe([]);
});

test('jádro akcí nezná jména tříd rizika ani jejich moduly, jen rozhraní a registr', function () {
    $names = RegistryModules::names(RISK_DIR, ['Risk']);

    expect($names)->toContain('free', 'customer_never')
        ->and(RegistryModules::literalsInCore(RISK_DIR, ['Risk'], $names))->toBe([])
        ->and(RegistryModules::moduleClassesInCore(RISK_DIR, ['Risk'], ['ActionsServiceProvider.php']))->toBe([]);
});
