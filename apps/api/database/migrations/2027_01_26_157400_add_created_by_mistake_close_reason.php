<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nový důvod uzavření `created_by_mistake` (#1574, zakladatel 25. 11. 2026): omylem založená zakázka se nemaže, uzavře
 * se s tímhle důvodem. Výčet hodnot drží `CloseReason`, kontrola v databázi je jeho kopie. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table jobs drop constraint jobs_close_reason_check');
        DB::statement("alter table jobs add constraint jobs_close_reason_check check (close_reason is null or close_reason in ('customer_rejected', 'customer_unresponsive', 'price', 'customer_cancelled', 'company_cancelled', 'other', 'created_by_mistake'))");
    }

    public function down(): void
    {
        DB::statement('alter table jobs drop constraint jobs_close_reason_check');
        DB::statement("alter table jobs add constraint jobs_close_reason_check check (close_reason is null or close_reason in ('customer_rejected', 'customer_unresponsive', 'price', 'customer_cancelled', 'company_cancelled', 'other'))");
    }
};
