<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výsledek příkazu `rejected`: akce příkaz odmítla podle stavu nebo vstupu (`Rejection`).
 * Jako ostatní odmítnutí zůstává v historii a do unikátu idempotenčního klíče nepatří.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table action_invocations drop constraint action_invocations_outcome_check');
        DB::statement("alter table action_invocations add constraint action_invocations_outcome_check check (outcome in ('pending', 'ok', 'rejected_hard_limit', 'rejected_signature', 'conflict', 'rejected'))");
    }

    public function down(): void
    {
        DB::statement('alter table action_invocations drop constraint action_invocations_outcome_check');
        DB::statement("alter table action_invocations add constraint action_invocations_outcome_check check (outcome in ('pending', 'ok', 'rejected_hard_limit', 'rejected_signature', 'conflict'))");
    }
};
