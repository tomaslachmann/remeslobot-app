<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Běžící tah si posune rozsah vstupů o zprávy dopsané za běhu (#844). Skončený tah dál hlídá trigger.
        DB::statement('grant update (last_input_id) on assistant_turns to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('revoke update (last_input_id) on assistant_turns from '.Roles::APP);
    }
};
