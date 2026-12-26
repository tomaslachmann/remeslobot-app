<?php

use App\Domain\Rooms\Outbound\Templates\MessageTemplate;

/*
 * Oblast šablony zprávy je výslovná (#1613): jádro šablon výchozí oblast nedává, každý modul šablony zařazení říká
 * sám, buď oblast samostatnosti, nebo `null` (šablona, kterou myšlení neposílá). Modul bez `area()` PHP nenačte.
 */

test('jádro šablon nedává výchozí oblast', function () {
    expect((new ReflectionMethod(MessageTemplate::class, 'area'))->isAbstract())->toBeTrue();
});
