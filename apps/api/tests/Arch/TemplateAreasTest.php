<?php

use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use Tests\Support\Arch\PhpFiles;

/*
 * Oblast šablony zprávy je výslovná (#1613): jádro šablon výchozí oblast nedává, každý modul šablony (i testovací)
 * zařazení říká sám, buď oblast samostatnosti, nebo `null` (neutrální šablona). Šablona bez výslovné oblasti neprojde.
 */

/**
 * Konkrétní moduly šablon z kódu a z podpory testů (bez kontejneru: architektonický test aplikaci nespouští).
 *
 * @return list<class-string<MessageTemplate>>
 */
function explicitAreaTemplates(): array
{
    $found = [];
    foreach ([...PhpFiles::classesUnder('app'), ...PhpFiles::classesUnder('tests/Support')] as $class) {
        if (class_exists($class) && is_subclass_of($class, MessageTemplate::class) && (new ReflectionClass($class))->isInstantiable()) {
            $found[] = $class;
        }
    }

    return $found;
}

test('jádro šablon nedává výchozí oblast', function () {
    expect((new ReflectionMethod(MessageTemplate::class, 'area'))->isAbstract())->toBeTrue();
});

test('každá šablona zprávy říká svou oblast sama: oblast samostatnosti, nebo neutrální `null`', function () {
    $templates = explicitAreaTemplates();

    expect($templates)->not->toBe([]);
    foreach ($templates as $class) {
        expect((new ReflectionMethod($class, 'area'))->getDeclaringClass()->getName())->toBe($class, "Šablona {$class} neříká oblast výslovně.");

        $area = (new ReflectionClass($class))->newInstanceWithoutConstructor()->area();
        expect($area === null || is_subclass_of($area, TemplateArea::class))->toBeTrue("Šablona {$class} vrací oblast mimo oblasti zpráv.");
    }
});
