<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;

it('vrací pouze vlastní uživatele a členy zvolené firmy a vlastní členství napříč firmami', function () {
    [$a, $b] = Firmy::dve();
    $both = Firmy::memberOfBoth($a, $b);
    $onlyA = Firmy::user();
    $onlyB = Firmy::user();
    Firmy::clen($a, $onlyA);
    Firmy::clen($b, $onlyB);

    expect(DB::table('users')->count())->toBe(0)
        ->and(DB::table('memberships')->count())->toBe(0);
    UserContext::run($onlyA->id, function () use ($b, $both, $onlyA, $onlyB) {
        expect(DB::table('users')->pluck('id')->all())->toBe([$onlyA->id]);
        CompanyContext::run($b->id, function () use ($both, $onlyA, $onlyB) {
            expect(DB::table('users')->pluck('id')->all())->toEqualCanonicalizing([$onlyA->id, $both->id, $onlyB->id]);
        });
    });
    UserContext::run($both->id, function () use ($a, $b, $both) {
        expect(DB::table('memberships')->where('user_id', $both->id)->pluck('company_id')->all())->toEqualCanonicalizing([$a->id, $b->id]);
        expect(DB::table('memberships')->count())->toBe(2);
    });
});

it('dovolí měnit jen vlastní údaje v akci a nikdy mazat aplikační rolí', function () {
    [$a] = Firmy::dve();
    $first = Firmy::user();
    $other = Firmy::user();
    Firmy::clen($a, $first);
    Firmy::clen($a, $other);
    UserContext::run($first->id, function () use ($a, $first, $other) {
        expect(fn () => CompanyContext::run($a->id, fn () => DB::table('users')->where('id', $first->id)->update(['name' => 'X'])))
            ->toThrow(QueryException::class);
        app(Actions::class)->run(Actor::system($a->id), new class($first->id, $other->id) implements Action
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

it('bez kontextu najde telefonem pouze ID přes omezenou funkci', function () {
    $user = Firmy::user();
    $row = DB::selectOne('select public.find_user_id_by_phone(?) as id', [$user->phone]);
    expect((array) $row)->toBe(['id' => $user->id])
        ->and(DB::table('users')->where('phone', $user->phone)->first())->toBeNull()
        ->and(DB::scalar('select public.find_user_id_by_phone(?)', ['+420000000000']))->toBeNull();
    $fn = DB::connection(Connections::OWNER)->selectOne(<<<'SQL'
        select prosecdef, proconfig, has_function_privilege('public', oid, 'execute') as public_execute
        from pg_proc where oid = 'public.find_user_id_by_phone(text)'::regprocedure
        SQL);
    expect($fn->prosecdef)->toBeTrue()->and($fn->public_execute)->toBeFalse()
        ->and($fn->proconfig)->toContain('search_path=pg_catalog');
});

it('vrací uživatelský kontext po vnoření, chybě i skončení transakce', function () {
    $user = Firmy::user();
    $other = Firmy::user();
    UserContext::run($user->id, function () use ($user, $other) {
        expect(UserContext::run($user->id, fn () => DB::scalar("select current_setting('app.user_id', true)")))->toBe($user->id)
            ->and(fn () => UserContext::run($other->id, fn () => null))->toThrow(LogicException::class, 'přepnout nejde');
    });
    expect(UserContext::current())->toBeNull()->and(DB::scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
    expect(fn () => UserContext::run($user->id, fn () => DB::statement('select 1/0')))->toThrow(QueryException::class);
    expect(UserContext::current())->toBeNull()->and(DB::scalar("select current_setting('app.user_id', true)"))->toBeIn(['', null]);
});

it('před přihlášením najde Apple a Google jen podle jejich vlastního identifikátoru', function () {
    [$company] = Firmy::dve();
    $id = (string) Str::uuid7();
    UserContext::run($id, fn () => app(Actions::class)->run(Actor::system($company->id), new VlozRadek('users', [
        'id' => $id,
        'apple_subject' => 'apple-subject',
        'google_subject' => 'google-subject',
    ])));
    foreach (['apple' => 'apple-subject', 'google' => 'google-subject'] as $provider => $identifier) {
        expect((array) DB::selectOne("select public.find_user_id_by_{$provider}(?) as id", [$identifier]))->toBe(['id' => $id]);
        expect(DB::scalar("select public.find_user_id_by_{$provider}(?)", ['absent']))->toBeNull();
        $fn = DB::connection(Connections::OWNER)->selectOne("select prosecdef, proconfig, has_function_privilege('public', oid, 'execute') as public_execute from pg_proc where oid = 'public.find_user_id_by_{$provider}(text)'::regprocedure");
        expect($fn->prosecdef)->toBeTrue()->and($fn->public_execute)->toBeFalse()->and($fn->proconfig)->toContain('search_path=pg_catalog');
    }
});

it('po zachycené SQL chybě a na jiném spojení nezůstane uživatelský kontext', function () {
    $user = Firmy::user();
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
