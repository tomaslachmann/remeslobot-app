<?php

use App\Domain\Subscriptions\Periods\Year\YearlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Subscriptions;

/*
 * Izolace firem u předplatného (#317, ADR 0038): firma B nevidí předplatné firmy A, příkaz
 * s jeho ID je 404 a databáze odmítne řádek s firmou mimo kontext. Los cenového bodu čte přes
 * firmy jen počty úzkou funkcí `SECURITY DEFINER` (ADR 0038).
 */

it('firma B nevidí předplatné firmy A a každá má svoje', function () {
    [$a, $b] = Companies::two();
    Subscriptions::start($a);

    expect(CompanyActions::count($a, 'subscriptions'))->toBe(1)
        ->and(CompanyActions::count($b, 'subscriptions'))->toBe(0);

    Subscriptions::start($b);

    expect(Subscriptions::of($a)->id)->not->toBe(Subscriptions::of($b)->id);
});

it('firma B nezmění předplatné firmy A: příkaz s jeho ID je 404', function () {
    [$a, $b] = Companies::two();
    $owner = Companies::memberOfBoth($a, $b);
    $id = Subscriptions::start($a)->data['subscription_id'];
    Subscriptions::start($b);

    expect(fn () => Subscriptions::choose($b, $owner, $id, YearlyBilling::NAME, 1))->toThrow(ModelNotFoundException::class)
        ->and(Subscriptions::of($a)->billing_period)->toBe('month')
        ->and(Subscriptions::of($a)->version)->toBe(1);
});

it('ID, které není UUID, je taky 404', function () {
    [$a] = Companies::two();
    $owner = Companies::user();
    Companies::addMember($a, $owner);
    Subscriptions::start($a);

    expect(fn () => Subscriptions::choose($a, $owner, 'neni-uuid', YearlyBilling::NAME, 1))->toThrow(ModelNotFoundException::class);
});

it('firma A nezapíše předplatné s company_id firmy B', function () {
    [$a, $b] = Companies::two();

    expect(fn () => CompanyActions::run($a, new InsertRow('subscriptions', Subscriptions::row($b->id))))->toThrow(QueryException::class);
});

it('funkce pro los vrátí jen počty předplatných tarifu na cenový bod a jen aplikaci', function () {
    $function = DB::selectOne("select pg_get_function_result(p.oid) as result, p.prosecdef, p.proconfig::text as config from pg_proc p where proname = 'subscription_price_point_counts'");
    $privilege = fn (string $role) => DB::scalar('select has_function_privilege(?, ?, ?)', [$role, 'public.subscription_price_point_counts(text)', 'EXECUTE']);
    [$a, $b] = Companies::two();
    CompanyActions::run($a, new InsertRow('subscriptions', Subscriptions::row($a->id, ['plan' => 'other_plan', 'price_point' => 69_000])));
    CompanyActions::run($b, new InsertRow('subscriptions', Subscriptions::row($b->id, ['price_point' => 39_000])));

    expect($function->result)->toBe('TABLE(price_point bigint, subscriptions bigint)')
        ->and($function->prosecdef)->toBeTrue()
        ->and($function->config)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and($privilege('public'))->toBeFalse()
        ->and($privilege(Roles::RETENTION))->toBeFalse()
        ->and($privilege(Roles::APP))->toBeTrue()
        ->and(array_map(fn (object $row) => (array) $row, DB::select('select * from subscription_price_point_counts(?)', [AssistantPlan::NAME])))
        ->toBe([['price_point' => 39_000, 'subscriptions' => 1]]);
});
