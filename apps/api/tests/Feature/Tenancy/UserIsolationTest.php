<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\UserAction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;

it('vrací pouze vlastní uživatele a členy zvolené firmy a vlastní členství napříč firmami', function () {
    [$a, $b] = Companies::two();
    $both = Companies::memberOfBoth($a, $b);
    $onlyA = Companies::user();
    $anotherA = Companies::user();
    $onlyB = Companies::user();
    Companies::addMember($a, $onlyA);
    Companies::addMember($a, $anotherA);
    Companies::addMember($b, $onlyB);

    expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('memberships')->count())->toBe(0);
    expect(CompanyContext::run($b->id, fn () => DB::table('users')->pluck('id')->all()))->toEqualCanonicalizing([$both->id, $onlyB->id]);
    UserContext::run($onlyA->id, function () use ($b, $both, $onlyA, $anotherA, $onlyB) {
        expect(DB::table('users')->pluck('id')->all())->toBe([$onlyA->id]);
        CompanyContext::run($b->id, function () use ($both, $onlyA, $anotherA, $onlyB) {
            expect(DB::table('users')->pluck('id')->all())->toEqualCanonicalizing([$onlyA->id, $both->id, $onlyB->id])
                ->not->toContain($anotherA->id);
        });
    });
    UserContext::run($both->id, function () use ($a, $b, $both) {
        expect(DB::table('memberships')->where('user_id', $both->id)->pluck('company_id')->all())->toEqualCanonicalizing([$a->id, $b->id]);
        expect(DB::table('memberships')->count())->toBe(2);
    });
});

it('dovolí měnit jen vlastní údaje v akci a nikdy mazat aplikační rolí', function () {
    [$a] = Companies::two();
    $first = Companies::user();
    $other = Companies::user();
    Companies::addMember($a, $first);
    Companies::addMember($a, $other);
    UserContext::run($first->id, function () use ($a, $first, $other) {
        expect(fn () => CompanyContext::run($a->id, fn () => DB::table('users')->where('id', $first->id)->update(['name' => 'X'])))
            ->toThrow(QueryException::class);
        app(Actions::class)->run(Actor::user($first->id), new class($first->id, $other->id) implements UserAction
        {
            public function __construct(public string $first, public string $other) {}

            public function handle(ActionContext $context): array
            {
                return [
                    'self' => DB::table('users')->where('id', $this->first)->update(['name' => 'Změna']),
                    'other' => DB::table('users')->where('id', $this->other)->update(['name' => 'Cizí']),
                ];
            }
        });
        expect(CompanyContext::run($a->id, fn () => DB::table('users')->where('id', $first->id)->value('name')))->toBe('Změna')
            ->and(CompanyContext::run($a->id, fn () => DB::table('users')->where('id', $other->id)->value('name')))->not->toBe('Cizí');
        expect(fn () => DB::transaction(fn () => DB::table('users')->where('id', $first->id)->delete()))->toThrow(QueryException::class);
    });
});

it('vrací uživatelský kontext po vnoření, chybě i skončení transakce', function () {
    $user = Companies::user();
    $other = Companies::user();
    UserContext::run($user->id, function () use ($user, $other) {
        expect(UserContext::run($user->id, fn () => DB::scalar("select current_setting('app.user_id', true)")))->toBe($user->id)
            ->and(fn () => UserContext::run($other->id, fn () => null))->toThrow(LogicException::class, 'přepnout nejde');
    });
    expect(UserContext::current())->toBeNull()->and(DB::scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
    expect(fn () => UserContext::run($user->id, fn () => DB::statement('select 1/0')))->toThrow(QueryException::class);
    expect(UserContext::current())->toBeNull()->and(DB::scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
});

it('po zachycené SQL chybě a na jiném spojení nezůstane uživatelský kontext', function () {
    $user = Companies::user();
    expect(fn () => UserContext::run($user->id, function () {
        try {
            DB::statement('select 1/0');
        } catch (QueryException) {
            // Chybu zachytí volající, transakce ale zůstává zablokovaná až do rollbacku.
        }
    }))->toThrow(QueryException::class);
    expect(UserContext::current())->toBeNull()->and(DB::scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
    UserContext::run($user->id, function () use ($user) {
        expect(DB::connection(Connections::LOG)->scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
        expect(DB::scalar("select current_setting('app.user_id', true)"))->toBe($user->id);
    });
});
