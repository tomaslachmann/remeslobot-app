<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Přihlášení a zařízení (#13): zařízení, přístupové tokeny a souhlasy jsou uživatelské tabulky
 * (`UserTable`), přihlašovací kódy technická tabulka před ověřením uživatele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'devices', [Roles::APP]);
        $app = DB::getQueryGrammar()->wrap(Roles::APP);

        // Ověřené identifikátory zapisuje registrace a doplnění identity; měnit ani mazat je aplikace
        // nesmí. Vložit jde jen identitu, kterou v transakci ověřil způsob přihlášení.
        DB::statement("grant insert on public.user_identities to {$app}");
        UserTable::requireVerifiedIdentity();

        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('platform', 16);
            $table->text('push_token')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'id']);
        });
        DB::statement("alter table devices add constraint devices_platform_check check (platform in ('ios', 'android'))");
        UserTable::enableRls('devices');

        Schema::create('access_tokens', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('device_id');
            // SHA-256 tokenu (malá hex); samotný token server nikde neukládá.
            $table->char('token_hash', 64)->unique();
            // Poslední použití: token vyprší po `sign_in.token.idle_days` nečinnosti (#13).
            $table->timestampTz('last_used_at');
            $table->timestampsTz();
            // Token patří zařízení téhož uživatele.
            $table->foreign(['user_id', 'device_id'])->references(['user_id', 'id'])->on('devices')->restrictOnDelete();
            $table->index('device_id');
        });
        UserTable::enableRls('access_tokens');

        Schema::create('user_consents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('version', 32);
            $table->timestampTz('given_at');
            $table->timestampsTz();
            $table->unique(['user_id', 'kind', 'version']);
        });
        // Jméno souhlasu z registru (App\Domain\Users\Consents), stejný tvar jako Named::PATTERN.
        DB::statement("alter table user_consents add constraint user_consents_kind_check check (kind ~ '".Named::PATTERN."')");
        UserTable::enableRls('user_consents');

        // Kód z SMS před ověřením uživatele: jen otisky (HMAC telefonu a kódu), žádný telefon.
        Schema::create('sign_in_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('phone_hash', 64)->unique();
            $table->char('code_hash', 64)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('sent_at')->nullable();
            // Kolik kódů odešlo od začátku 24hodinového okna (denní strop na číslo).
            $table->unsignedSmallInteger('sent_count')->default(0);
            $table->timestampTz('sent_window_start')->nullable();
            $table->timestampsTz();
        });

        // Zámky špatných kódů podle klíče (číslo + adresa, číslo + zařízení, samotné číslo),
        // jen otisky klíčů (#13).
        Schema::create('sign_in_locks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('key_hash', 64)->unique();
            $table->unsignedSmallInteger('failed_attempts')->default(0);
            $table->timestampTz('window_start')->nullable();
            $table->timestampTz('locked_until')->nullable();
            $table->timestampsTz();
        });

        // Jednorázový nonce pro Apple a Google (jen otisk), před ověřením uživatele.
        Schema::create('sign_in_nonces', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('nonce_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('created_at');
        });

        UserTable::lookupFunction('find_user_id_by_access_token', <<<'SQL'
            select user_id from public.access_tokens where token_hash = $1
            SQL);
        // Retence: tokeny po nečinnosti a jejich zařízení najde jen tato funkce (jen ID), smaže
        // je pak akce za uživatele pod jeho RLS (#13).
        UserTable::retentionFunction('idle_access_token_devices', 'idle_before timestamptz, max_rows integer',
            'table (user_id uuid, device_id uuid)', <<<'SQL'
                select user_id, device_id from public.access_tokens where last_used_at < $1 order by last_used_at limit $2
                SQL);
    }

    public function down(): void
    {
        DB::statement('drop function if exists public.idle_access_token_devices(timestamptz, integer)');
        DB::statement('drop function if exists public.find_user_id_by_access_token(text)');
        Schema::dropIfExists('sign_in_nonces');
        Schema::dropIfExists('sign_in_locks');
        Schema::dropIfExists('sign_in_codes');
        Schema::dropIfExists('user_consents');
        Schema::dropIfExists('access_tokens');
        Schema::dropIfExists('devices');
        DB::statement('drop policy if exists user_identity_verified on public.user_identities');
        DB::statement('revoke insert on public.user_identities from '.DB::getQueryGrammar()->wrap(Roles::APP));
    }
};
