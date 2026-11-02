<?php

use App\Domain\Ai\Internal\Drivers;
use App\Domain\Events\EventTypes;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Screening\SenderScreens;
use App\Support\Registry\NamedRegistry;

// EventTypes indexuje i podle třídy a používá jména s tečkou uložená v logu.
test('pojmenované registry dědí společnou kontrolu a vyhledávání', function () {
    $root = realpath(__DIR__.'/../../app/Domain');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $registries = [Drivers::class, IdentifierTypes::class, Channels::class, SenderScreens::class];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || ! preg_match('/(?:Registry|Types)\.php$/', $file->getFilename())) {
            continue;
        }

        $class = 'App\\Domain\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getRealPath(), strlen($root) + 1));
        if ($class !== EventTypes::class && class_exists($class) && ! (new ReflectionClass($class))->isAbstract()) {
            $registries[] = $class;
        }
    }

    foreach (array_unique($registries) as $registry) {
        expect(is_subclass_of($registry, NamedRegistry::class))->toBeTrue("{$registry} musí dědit NamedRegistry.");

        $constructor = (new ReflectionClass($registry))->getConstructor();
        if ($constructor !== null && $constructor->getDeclaringClass()->getName() !== NamedRegistry::class) {
            $lines = file($constructor->getFileName());
            $source = implode('', array_slice($lines, $constructor->getStartLine() - 1, $constructor->getEndLine() - $constructor->getStartLine() + 1));
            expect($source)->toContain('parent::__construct(');
        }
    }
});

test('přímé ověření jedinečnosti používají jen registry událostí a společný registr', function () {
    $root = realpath(__DIR__.'/../../app');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $allowed = [
        'Domain/Events/EventTypes.php',
        'Domain/Events/EventConsumers.php',
        'Support/Registry/NamedRegistry.php',
    ];
    $violations = [];

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $relative = substr($file->getRealPath(), strlen($root) + 1);
        if (str_contains(file_get_contents($file->getRealPath()), 'UniqueNames::index(') && ! in_array($relative, $allowed, true)) {
            $violations[] = $relative;
        }
    }

    expect($violations)->toBe([]);
});
