<?php

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\RiskClass;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\UndeclaredCommit;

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

    foreach (ActionTypes::company() as $type) {
        $claimed = array_filter($modules, fn (RiskClass $module) => array_filter($module->markers(), fn (string $marker) => is_a($type, $marker, true)) !== []);

        if ($claimed === []) {
            $undeclared[] = $type;
        }
    }

    expect(array_map(fn (RiskClass $module) => $module->name(), $modules))->toEqualCanonicalizing(['free', 'free_for_user', 'confirm_until_granted', 'always_confirm', 'customer_never'])
        ->and($undeclared)->toBe([]);
});

test('jádro akcí nezná jména tříd rizika ani jejich moduly, jen rozhraní a registr', function () {
    $names = RegistryModules::names(RISK_DIR, ['Risk']);

    expect($names)->toContain('free', 'customer_never')
        ->and(RegistryModules::literalsInCore(RISK_DIR, ['Risk'], $names))->toBe([])
        ->and(RegistryModules::moduleClassesInCore(RISK_DIR, ['Risk'], ['ActionsServiceProvider.php']))->toBe([]);
});

/**
 * Typy, které se ptají na povolení nebo potvrzení (`ConfirmUntilGranted`, `RequiresSignature`,
 * `AlwaysConfirm`) a nedeklarují právě jedno z `ConcernsCustomer` a `ConcernsNoCustomer`.
 *
 * @param  list<class-string>  $types
 * @return list<class-string>
 */
function undeclaredCustomers(array $types): array
{
    $asks = fn (string $type): bool => array_filter([ConfirmUntilGranted::class, RequiresSignature::class, AlwaysConfirm::class], fn (string $marker) => is_a($type, $marker, true)) !== [];

    return array_values(array_filter($types, fn (string $type) => $asks($type) && is_a($type, ConcernsCustomer::class, true) === is_a($type, ConcernsNoCustomer::class, true)));
}

test('rozsah zákazníka (review #348 S3): každá akce, která se ptá na povolení nebo potvrzení, deklaruje zákazníka, nebo výslovně žádného', function () {
    expect(undeclaredCustomers(ActionTypes::company()))->toBe([]);
});

test('test deklarace zákazníka umí selhat: akce bez deklarace neprojde', function () {
    expect(undeclaredCustomers([UndeclaredCommit::class, CommitToCustomer::class]))->toBe([UndeclaredCommit::class]);
});
