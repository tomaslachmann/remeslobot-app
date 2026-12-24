<?php

use App\Support\Tenancy\Roles;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Token, kterým se při výmazu účtu zruší přihlášení přes Apple (#1627), zašifrovaný, nejvýš jeden na uživatele. K ničemu
 * jinému se nečte. Výmaz účtu si ho odloží mezi kroky po výmazu, řádek sám zmizí s účtem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'users', [Roles::APP]);
        Schema::create('apple_sign_in_tokens', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->restrictOnDelete();
            $table->text('sealed');
            $table->timestampsTz();
        });
        UserTable::enableRls('apple_sign_in_tokens');
        self::payloads("union all select 'apple_token', t.sealed from public.apple_sign_in_tokens t where t.user_id = \$1");
    }

    public function down(): void
    {
        self::payloads('');
        Schema::dropIfExists('apple_sign_in_tokens');
    }

    /** @param  literal-string  $more */
    private static function payloads(string $more): void
    {
        DB::statement(<<<SQL
            create or replace function public.account_erasure_payloads(erased_user uuid) returns table (kind text, payload text)
            language sql stable set search_path = pg_catalog, pg_temp
            as \$\$ select 'last_email', e.email::text from public.user_emails e where e.user_id = \$1 {$more} \$\$
            SQL);
    }
};
