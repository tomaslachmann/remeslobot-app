<?php

use App\Support\Tenancy\Internal\DeleteGuardFunctions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DeleteGuardFunctions::install(DB::connection(), allowPrivileged: true);
    }

    public function down(): void
    {
        DeleteGuardFunctions::install(DB::connection(), allowPrivileged: false);
    }
};
