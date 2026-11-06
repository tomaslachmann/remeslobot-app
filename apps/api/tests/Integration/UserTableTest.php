<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\UserAction;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\UserInsert;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

it('stejné uživatelské politiky chrání i budoucí tabulku zařízení', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->statement('create table test_user_devices (id uuid primary key, user_id uuid not null)');
    try {
        UserTable::enableRls('test_user_devices', connection: Connections::OWNER);
        $first = Companies::user();
        $other = Companies::user();
        $device = (string) Str::uuid7();
        UserContext::run($first->id, fn () => app(Actions::class)->run(Actor::user($first->id), new UserInsert('test_user_devices', [
            'id' => $device, 'user_id' => $first->id,
        ])));
        expect(DB::table('test_user_devices')->count())->toBe(0)
            ->and(UserContext::run($other->id, fn () => DB::table('test_user_devices')->count()))->toBe(0)
            ->and(UserContext::run($first->id, fn () => DB::table('test_user_devices')->count()))->toBe(1);
        expect(fn () => UserContext::run($other->id, fn () => app(Actions::class)->run(Actor::user($other->id), new UserInsert('test_user_devices', [
            'id' => (string) Str::uuid7(), 'user_id' => $first->id,
        ]))))->toThrow(QueryException::class);
        expect(fn () => UserContext::run($first->id, fn () => DB::table('test_user_devices')->delete()))->toThrow(QueryException::class);
    } finally {
        $owner->statement('drop table test_user_devices');
    }
});

it('ověřené identity nachází pouze úzké funkce, neověřené nenahrazují účet', function () {
    $first = Companies::user();
    $second = Companies::user();
    $owner = DB::connection(Connections::OWNER);
    foreach (['phone' => '+420600111222', 'apple' => 'apple-subject', 'google' => 'google-subject'] as $kind => $value) {
        $owner->table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $first->id, 'kind' => $kind,
            'identifier' => $value, 'verified_at' => now(),
        ]);
        expect((array) DB::selectOne("select public.find_user_id_by_{$kind}(?) as id", [$value]))->toBe(['id' => $first->id]);
        expect(DB::scalar("select public.find_user_id_by_{$kind}(?)", ['absent']))->toBeNull();
    }
    $owner->table('user_identities')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $second->id, 'kind' => 'phone',
        'identifier' => '+420600333444', 'verified_at' => null,
    ]);
    expect(DB::scalar('select public.find_user_id_by_phone(?)', ['+420600333444']))->toBeNull()
        ->and(UserContext::run($second->id, fn () => DB::table('user_identities')->count()))->toBe(1)
        ->and(UserContext::run($first->id, fn () => DB::table('user_identities')->count()))->toBe(3);
    // Vložit jde jen identitu, kterou v téže transakci ověřil způsob přihlášení (#13): obecná
    // uživatelská akce si nepřivlastní ani dosud volnou identitu.
    expect(fn () => UserContext::run($second->id, fn () => app(Actions::class)->run(Actor::user($second->id), new UserInsert('user_identities', [
        'id' => (string) Str::uuid7(), 'user_id' => $second->id, 'kind' => 'apple', 'identifier' => 'stolen', 'verified_at' => now(),
    ]))))->toThrow(QueryException::class);
});

it('ani vlastník nemůže bez ověřovacího toku změnit svou přihlašovací identitu', function () {
    $user = Companies::user();
    $identityId = (string) Str::uuid7();
    DB::connection(Connections::OWNER)->table('user_identities')->insert([
        'id' => $identityId, 'user_id' => $user->id, 'kind' => 'apple',
        'identifier' => 'owned', 'verified_at' => now(),
    ]);
    $change = new class($identityId) implements UserAction
    {
        public function __construct(public string $id) {}

        public function handle(ActionContext $context): array
        {
            DB::table('user_identities')->where('id', $this->id)->update(['identifier' => 'foreign']);

            return [];
        }
    };
    expect(fn () => app(Actions::class)->run(Actor::user($user->id), $change))->toThrow(QueryException::class);
    expect(DB::scalar('select public.find_user_id_by_apple(?)', ['owned']))->toBe($user->id)
        ->and(DB::scalar('select public.find_user_id_by_apple(?)', ['foreign']))->toBeNull();
});
