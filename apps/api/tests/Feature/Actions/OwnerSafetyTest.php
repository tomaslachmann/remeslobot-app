<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\CreatesOwner;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Actions\UserAction;
use Illuminate\Support\Str;
use Tests\Support\Actions\CountingUserAction;
use Tests\Support\Actions\DeleteInvocation;
use Tests\Support\Actions\DeleteUserInvocation;
use Tests\Support\Actions\NestedAction;
use Tests\Support\Actions\NestedUserAction;
use Tests\Support\Akce\Pocitadlo;
use Tests\Support\Firmy;

it('neprovede žádný vedlejší účinek akce za neexistující firmu', function () {
    Pocitadlo::$provedeno = 0;
    expect(fn () => app(Actions::class)->run(Actor::system((string) Str::uuid7()), new Pocitadlo))
        ->toThrow(RuntimeException::class, 'neexistuje')
        ->and(Pocitadlo::$provedeno)->toBe(0);
});

it('neprovede žádný vedlejší účinek akce za neexistujícího uživatele', function () {
    Pocitadlo::$provedeno = 0;
    expect(fn () => app(Actions::class)->run(Actor::user((string) Str::uuid7()), new CountingUserAction))
        ->toThrow(RuntimeException::class, 'neexistuje')
        ->and(Pocitadlo::$provedeno)->toBe(0);
});

it('odmítne vnořenou akci s idempotenčním klíčem před jejím provedením', function (?string $outerKey) {
    [$company] = Firmy::dve();
    Pocitadlo::$provedeno = 0;
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), new NestedAction('inner'), $outerKey))
        ->toThrow(LogicException::class, 'Vnořen')
        ->and(Pocitadlo::$provedeno)->toBe(0);
})->with(['vnější bez klíče' => [null], 'vnější s klíčem' => ['outer']]);

it('nezvrátitelně nedeklaruje úspěch, když záznam příkazu zmizel', function (bool $personal) {
    if ($personal) {
        $user = Firmy::user();
        $actor = Actor::user($user->id);
        $action = new DeleteUserInvocation;
    } else {
        [$company] = Firmy::dve();
        $actor = Actor::system($company->id);
        $action = new DeleteInvocation;
    }
    expect(fn () => app(Actions::class)->run($actor, $action, 'delete-self'))
        ->toThrow(RuntimeException::class, 'Záznam');
})->with(['firemní' => [false], 'uživatelský' => [true]]);

it('vnořená akce bez klíče dál funguje a vnější klíč se přehraje', function () {
    [$company] = Firmy::dve();
    Pocitadlo::$provedeno = 0;
    $actor = Actor::system($company->id);
    $action = new NestedAction(null);
    $first = app(Actions::class)->run($actor, $action, 'outer');
    $again = app(Actions::class)->run($actor, $action, 'outer');
    expect($first->ok())->toBeTrue()->and($again->replayed)->toBeTrue()->and(Pocitadlo::$provedeno)->toBe(1);
});

it('zákaz vnořeného klíče nezůstane v procesu po chybě', function () {
    [$company] = Firmy::dve();
    $actor = Actor::system($company->id);
    expect(fn () => app(Actions::class)->run($actor, new NestedAction('inner'), 'outer'))->toThrow(LogicException::class);
    expect(app(Actions::class)->run($actor, new Pocitadlo, 'after-error')->ok())->toBeTrue();
});

it('vnořený klíč je zakázaný i u uživatelských akcí', function () {
    $user = Firmy::user();
    Pocitadlo::$provedeno = 0;
    expect(fn () => app(Actions::class)->run(Actor::user($user->id), new NestedUserAction('inner'), 'outer'))
        ->toThrow(LogicException::class, 'Vnořen')
        ->and(Pocitadlo::$provedeno)->toBe(0);
});

it('akce zakládající vlastníka nemůže skončit úspěchem bez jeho vytvoření', function (bool $personal) {
    $actor = $personal ? Actor::user((string) Str::uuid7()) : Actor::system((string) Str::uuid7());
    $action = $personal
        ? new class implements CreatesOwner, UserAction
        {
            public function handle(ActionContext $context): array
            {
                return [];
            }
        }
    : new class implements CreatesOwner, Free
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }
    };

    expect(fn () => app(Actions::class)->run($actor, $action))->toThrow(RuntimeException::class, 'vlastník');
})->with(['firma' => [false], 'uživatel' => [true]]);
