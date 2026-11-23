<?php

use App\Domain\Ai\Internal\Drivers;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\Documents\VatModes\VatModes;
use App\Domain\Events\EventTypes;
use App\Domain\Files\Scanning\VirusScanners;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Push\Gateways\PushGateways;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Sms\Drivers\SmsDrivers;
use App\Domain\Users\Consents\Consents;
use App\Domain\Users\Methods\SignInMethods;
use App\Support\Registry\NamedRegistry;
use Tests\Support\Arch\PhpFiles;

// EventTypes indexuje i podle třídy a používá jména s tečkou uložená v logu.
test('pojmenované registry dědí společnou kontrolu a vyhledávání', function () {
    $registries = [Drivers::class, IdentifierTypes::class, Channels::class, SenderScreens::class, SignInMethods::class, Consents::class, SmsDrivers::class, VirusScanners::class, RuleKinds::class, VatModes::class, PriceBases::class, PushGateways::class];

    foreach (PhpFiles::classesUnder('app/Domain') as $class) {
        if (preg_match('/(?:Registry|Types)$/', $class) === 1 && $class !== EventTypes::class
            && class_exists($class) && ! (new ReflectionClass($class))->isAbstract()) {
            $registries[] = $class;
        }
    }

    foreach (array_unique($registries) as $registry) {
        expect(is_subclass_of($registry, NamedRegistry::class))->toBeTrue("{$registry} musí dědit NamedRegistry.");

        $constructor = (new ReflectionClass($registry))->getConstructor();
        if ($constructor !== null && $constructor->getDeclaringClass()->getName() !== NamedRegistry::class) {
            $lines = file((string) $constructor->getFileName()) ?: [];
            $source = implode('', array_slice($lines, $constructor->getStartLine() - 1, $constructor->getEndLine() - $constructor->getStartLine() + 1));
            expect($source)->toContain('parent::__construct(');
        }
    }
});

test('přímé ověření jedinečnosti používají jen registry událostí a společný registr', function () {
    $allowed = [
        'app/Domain/Events/EventConsumers.php',
        'app/Domain/Events/EventTypes.php',
        // Šablona vrací oblast jako třídu (`MessageTemplate::area()`, výchozí oblast do TODO(#58)), takže registr
        // oblastí nemůže být `NamedRegistry` (jádro by odkazovalo na modul). TODO(#58): po zařazení všech šablon ano.
        'app/Domain/Rooms/Outbound/TemplateAreas/TemplateAreas.php',
        'app/Support/Registry/NamedRegistry.php',
    ];
    $using = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'UniqueNames::index(')));

    expect(array_values(array_diff($using, $allowed)))->toBe([]);
});
