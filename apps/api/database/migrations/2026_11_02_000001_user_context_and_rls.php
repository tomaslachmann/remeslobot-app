<?php

use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        // Ověřená ID poskytovatelů, nikoli e-mail, který se může měnit.
        Schema::table('users', function (Blueprint $table) {
            $table->string('apple_subject')->nullable()->unique();
            $table->string('google_subject')->nullable()->unique();
        });
        UserTable::enableRls('users', 'id', additionalRead: <<<'SQL'
            exists (select 1 from public.memberships m
                    where m.user_id = users.id
                      and m.company_id = nullif(current_setting('app.company_id', true), '')::uuid)
            SQL);
        DB::statement('revoke delete on public.users from '.DB::getQueryGrammar()->wrap(Roles::APP));
        DB::statement(<<<'SQL'
            create policy membership_user_select on public.memberships for select
            using (user_id = nullif(current_setting('app.user_id', true), '')::uuid)
            SQL);

        // Funkce patří vlastníkovi tabulky. FORCE RLS platí i pro něj, proto zvláštní
        // čtecí politika jen pro jeho roli. Aplikace smí funkci pouze volat, ne převzít roli.
        $ownerName = DB::scalar('select current_user');
        assert(is_string($ownerName));
        if (DB::scalar("select pg_has_role(?, ?, 'MEMBER')", [Roles::APP, $ownerName]) === true) {
            throw new LogicException('Aplikační role nesmí být členem role vlastníka funkcí pro přihlášení.');
        }
        $owner = DB::getQueryGrammar()->wrap($ownerName);
        DB::statement("create policy users_identity_lookup on public.users for select to {$owner} using (true)");
        foreach (['phone' => 'phone', 'apple' => 'apple_subject', 'google' => 'google_subject'] as $provider => $column) {
            DB::statement("create or replace function public.find_user_id_by_{$provider}(identifier text) returns uuid
                language sql stable security definer set search_path = pg_catalog
                as 'select id from public.users where {$column} = identifier'");
            DB::statement("revoke all on function public.find_user_id_by_{$provider}(text) from public");
            DB::statement("grant execute on function public.find_user_id_by_{$provider}(text) to ".DB::getQueryGrammar()->wrap(Roles::APP));
        }

        // API nepoužívá webové relace: mobil má tokeny, portál vlastní odkazy.
        Schema::dropIfExists('sessions');
    }

    public function down(): void
    {
        foreach (['phone', 'apple', 'google'] as $provider) {
            DB::statement("drop function if exists public.find_user_id_by_{$provider}(text)");
        }
        DB::statement('drop policy if exists users_identity_lookup on public.users');
        DB::statement('drop policy if exists membership_user_select on public.memberships');
        foreach (['select', 'insert', 'update', 'delete'] as $command) {
            DB::statement("drop policy if exists user_{$command} on public.users");
        }
        DB::statement('drop trigger if exists require_action_for_delete on public.users');
        DB::statement('alter table public.users no force row level security');
        DB::statement('alter table public.users disable row level security');
        DB::statement('grant delete on public.users to '.DB::getQueryGrammar()->wrap(Roles::APP));
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['apple_subject', 'google_subject']);
        });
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
