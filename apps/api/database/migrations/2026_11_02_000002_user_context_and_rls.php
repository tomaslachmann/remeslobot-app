<?php

use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::create('user_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 16);
            $table->string('identifier');
            $table->timestampTz('verified_at')->nullable();
            $table->timestamps();
        });
        DB::statement("alter table user_identities add constraint user_identities_kind_check check (kind in ('phone', 'email', 'apple', 'google'))");
        DB::statement('create unique index user_identities_verified_identifier on user_identities (kind, identifier) where verified_at is not null');
        // Původní kontakty nejsou doložené jako ověřené: zachovat, ale nepoužít k přihlášení.
        foreach (DB::table('users')->get(['id', 'phone', 'email']) as $user) {
            foreach (['phone', 'email'] as $kind) {
                if ($user->{$kind} !== null) {
                    DB::table('user_identities')->insert([
                        'id' => (string) Str::uuid7(), 'user_id' => $user->id,
                        'kind' => $kind, 'identifier' => $user->{$kind}, 'verified_at' => null,
                    ]);
                }
            }
        }
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['phone', 'email']);
        });
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('state')->default('active');
        });
        DB::statement("alter table memberships add constraint memberships_state_check check (state in ('pending', 'active'))");
        DB::statement("alter table memberships alter column state set default 'pending'");
        DB::statement(<<<'SQL'
            create or replace function check_membership_acceptance() returns trigger language plpgsql as $$
            begin
                if tg_op = 'UPDATE' and new.user_id is distinct from old.user_id then
                    raise exception 'Vlastníka členství nelze změnit.' using errcode = '42501';
                end if;
                if new.state = 'active' and (tg_op = 'INSERT' or old.state is distinct from 'active') then
                    if new.user_id::text is distinct from nullif(current_setting('app.user_id', true), '')
                        or new.user_id::text is distinct from nullif(current_setting('app.action_actor_id', true), '') then
                        raise exception 'Členství smí přijmout jen pozvaný uživatel.' using errcode = '42501';
                    end if;
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger check_membership_acceptance before insert or update on memberships for each row execute function check_membership_acceptance()');

        UserTable::enableRls('users', 'id');
        UserTable::readableByCompanyMembers();
        UserTable::addOwnerRead();
        UserTable::enableRls('user_identities');
        $role = DB::getQueryGrammar()->wrap(Roles::APP);
        // Dokud #13 nezavede ověření poskytovatele, aplikace nesmí identity zapisovat.
        DB::statement("revoke insert, update, delete on public.user_identities from {$role}");
        DB::statement("revoke select, delete on public.users from {$role}");
        DB::statement("grant select (id, name, created_at, updated_at) on public.users to {$role}");

        Schema::create('user_action_invocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('actor_kind');
            $table->uuid('actor_id')->nullable();
            $table->string('command_type');
            $table->jsonb('input');
            $table->string('idempotency_key')->nullable();
            $table->string('outcome');
            $table->text('reason')->nullable();
            $table->jsonb('result')->nullable();
            $table->timestamps();
        });
        DB::statement('alter table user_action_invocations alter constraint user_action_invocations_user_id_foreign deferrable initially deferred');
        DB::statement("alter table user_action_invocations add constraint user_action_invocations_outcome_check check (outcome in ('pending', 'ok', 'rejected_hard_limit', 'rejected_signature', 'conflict', 'rejected'))");
        DB::statement("create unique index user_action_invocations_idempotency on user_action_invocations (user_id, idempotency_key) where outcome in ('pending', 'ok', 'conflict')");
        UserTable::enableRls('user_action_invocations');

        $ownerName = DB::scalar('select current_user');
        assert(is_string($ownerName));
        if (DB::scalar("select pg_has_role(?, ?, 'MEMBER')", [Roles::APP, $ownerName]) === true) {
            throw new LogicException('Aplikační role nesmí být členem role vlastníka přihlašovacích funkcí.');
        }
        if (DB::scalar('select rolsuper or rolbypassrls from pg_roles where rolname = ?', [$ownerName]) !== true) {
            throw new LogicException('Vlastník přihlašovacích funkcí musí mít BYPASSRLS.');
        }
        foreach (['phone', 'apple', 'google'] as $provider) {
            DB::statement("create or replace function public.find_user_id_by_{$provider}(identifier text) returns uuid
                language sql stable security definer set search_path = pg_catalog, pg_temp
                as 'select user_id from public.user_identities where kind = ''{$provider}'' and user_identities.identifier = \$1 and verified_at is not null'");
            DB::statement("revoke all on function public.find_user_id_by_{$provider}(text) from public");
            DB::statement("grant execute on function public.find_user_id_by_{$provider}(text) to {$role}");
        }
        Schema::dropIfExists('sessions');
    }

    public function down(): void
    {
        // Obnova starého modelu zachová kontakty, které v něm měly vlastní sloupec.
        foreach (['phone', 'apple', 'google'] as $provider) {
            DB::statement("drop function if exists public.find_user_id_by_{$provider}(text)");
        }
        Schema::dropIfExists('user_action_invocations');
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone')->nullable()->unique();
            $table->string('email')->nullable()->unique();
        });
        foreach (['phone', 'email'] as $kind) {
            DB::statement("update users set {$kind} = i.identifier from user_identities i where i.user_id = users.id and i.kind = ?", [$kind]);
        }
        Schema::dropIfExists('user_identities');
        DB::statement('drop policy if exists user_company_select on public.users');
        DB::statement('drop policy if exists membership_user_select on public.memberships');
        foreach (['select', 'insert', 'update', 'delete'] as $command) {
            DB::statement("drop policy if exists user_{$command} on public.users");
        }
        DB::statement('drop trigger if exists require_user_action_for_delete on public.users');
        DB::statement('alter table public.users no force row level security');
        DB::statement('alter table public.users disable row level security');
        DB::statement('drop trigger if exists check_membership_acceptance on memberships');
        DB::statement('drop function if exists check_membership_acceptance()');
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('state'));
        DB::statement('grant select, delete on public.users to '.DB::getQueryGrammar()->wrap(Roles::APP));
        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignUuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }
};
