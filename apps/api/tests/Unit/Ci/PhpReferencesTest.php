<?php

use Tests\Support\Ci\PhpReferences;

/*
 * Jména tříd z kódu PHP: deklarace a odkazy podle pravidel jmenných prostorů.
 */

it('přečte deklarace i odkazy podle importů, aliasů a jmenného prostoru', function () {
    $found = PhpReferences::of(<<<'PHP'
        <?php
        namespace App\Domain\Rooms;
        use App\Domain\Files\Upload;
        use App\Domain\Files\Scan as Check;
        use App\Domain\{Calendar\Day, People\Person as Human};
        use function strlen;
        final class Room extends Base {
            use Trackable;
            public function a(Upload $u, Check $c, Day $d, Human $h): \App\Domain\Jobs\Job { return new Sub\Thing; }
            public function b(): string { return function () use ($x) { return self::class; }; }
        }
        interface Door {}
        PHP);

    expect($found->declared)->toBe(['App\Domain\Rooms\Room', 'App\Domain\Rooms\Door'])
        ->and($found->references)->toContain(
            'App\Domain\Files\Upload', 'App\Domain\Files\Scan', 'App\Domain\Calendar\Day', 'App\Domain\People\Person',
            'App\Domain\Rooms\Base', 'App\Domain\Rooms\Trackable', 'App\Domain\Jobs\Job', 'App\Domain\Rooms\Sub\Thing',
        );
});

it('soubor bez jmenného prostoru (test Pestu) odkazuje jen přes importy', function () {
    $found = PhpReferences::of('<?php use Tests\Support\Rooms; it("a", fn () => Rooms::make());');

    expect($found->declared)->toBe([])->and($found->references)->toContain('Tests\Support\Rooms');
});

it('řetězcové literály bez uvozovek a pevné kusy řetězce s proměnnými', function () {
    $found = PhpReferences::of(<<<'PHP'
        <?php
        DB::table('costs')->where('id', 1);
        $this->getJson("/api/companies/{$company->id}/proposals");
        PHP);

    expect($found->strings)->toContain('costs', 'id', '/api/companies/', '/proposals');
});

it('plně kvalifikované jméno třídy aplikace nebo testů v řetězci je odkaz (kód pro podproces)', function () {
    $found = PhpReferences::of(<<<'PHP'
        <?php
        exec("php -r 'new Tests\\Support\\Rooms\\MoveRoomMessages(1);'");
        $class = 'App\Domain\Rooms\Room';
        $text = 'Apps\Other a App';
        PHP);

    expect($found->references)->toContain('Tests\Support\Rooms\MoveRoomMessages', 'App\Domain\Rooms\Room')
        ->and($found->references)->not->toContain('Apps\Other');
});

it('příkazy provideru s textem a plnými jmény tříd', function () {
    $statements = PhpReferences::statements(<<<'PHP'
        <?php
        namespace App\Domain\Costs;
        use App\Domain\Costs\Modes\Night\NightMode;
        final class CostsServiceProvider {
            public function register(): void {
                $this->app->tag([NightMode::class], self::MODES);
            }
        }
        PHP);

    expect($statements)->toContain(['text' => '$this -> app -> tag ( [ NightMode :: class ] , self :: MODES )', 'names' => ['App\Domain\Costs\app', 'App\Domain\Costs\tag', 'App\Domain\Costs\Modes\Night\NightMode', 'App\Domain\Costs\self', 'App\Domain\Costs\MODES']]);
});
