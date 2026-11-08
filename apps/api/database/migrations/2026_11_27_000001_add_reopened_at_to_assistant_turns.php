<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tah, jehož odpověď se zastavila při vrácení přiřazení: vstupy zase čekají na odpověď (#479).
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->timestampTz('reopened_at', 6)->nullable();
        });
        DB::statement('grant update (reopened_at) on assistant_turns to '.Roles::APP);
        // Na skončeném tahu se smí jednou zapsat jen `reopened_at`, všechno ostatní zůstává neměnné.
        DB::unprepared(<<<'SQL'
            create or replace function assistant_turns_finished() returns trigger language plpgsql as $$
            begin
                if old.state <> 'running'
                    and (old.reopened_at is not null or (to_jsonb(new) - 'reopened_at') is distinct from (to_jsonb(old) - 'reopened_at')) then
                    raise exception 'Tah % už skončil (%), měnit ho nejde.', old.id, old.state using errcode = 'check_violation';
                end if;
                return new;
            end
            $$;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function assistant_turns_finished() returns trigger language plpgsql as $$
            begin
                if old.state <> 'running' then
                    raise exception 'Tah % už skončil (%), měnit ho nejde.', old.id, old.state using errcode = 'check_violation';
                end if;
                return new;
            end
            $$;
            SQL);
        DB::statement('revoke update (reopened_at) on assistant_turns from '.Roles::APP);
        Schema::table('assistant_turns', function (Blueprint $table) {
            $table->dropColumn('reopened_at');
        });
    }
};
