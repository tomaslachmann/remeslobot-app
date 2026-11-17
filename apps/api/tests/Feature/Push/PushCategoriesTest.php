<?php

use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Push\Categories\PushCategories;
use Tests\Support\Arch\RegistryModules;

/*
 * Kategorie oznámení (#1143): každý druh návrhu má modul a registr odpovídá modulům v podsložkách.
 */

it('každý druh návrhu má kategorii oznámení a moduly jsou v podsložkách', function () {
    $categories = app(PushCategories::class);

    expect($categories->names())->toEqualCanonicalizing(RegistryModules::names('app/Domain/Push', ['Categories']));
    foreach (app(ProposalTypes::class)->names() as $name) {
        expect($categories->find($name))->not->toBeNull("Druh {$name} nemá kategorii.");
    }
});

it('druh návrhu bez kategorie je chyba registrace', function () {
    $empty = new PushCategories([]);

    expect(fn () => $empty->assertCovers(app(ProposalTypes::class)))->toThrow(LogicException::class);
});
