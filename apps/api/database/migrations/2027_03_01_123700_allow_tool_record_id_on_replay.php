<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Obnovené volání přepíše stejný řádek, ale původní ID v uloženém promptu už nesmí označovat nový výsledek.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('grant update (id) on assistant_tool_records to '.Roles::APP);
    }

    public function down(): void
    {
        DB::statement('revoke update (id) on assistant_tool_records from '.Roles::APP);
    }
};
