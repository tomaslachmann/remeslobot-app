<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zápis poptávky rozlišuje stranu (#1580): `customer` je část z rozhovoru se zákazníkem, kterou smí zákazník vidět,
 * `company` je zápis firmy, který zákazník nevidí. Na zakázku jsou tak nejvýš dva zápisy, po jednom na stranu.
 * Dosavadní řádky se vedou jako zápis firmy: je to bezpečnější strana, pro zákazníka skrytá (data před pilotem nejsou).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enquiry_briefs', function (Blueprint $table) {
            $table->string('side', 16)->default('company');
            $table->dropUnique(['company_id', 'job_id']);
            $table->unique(['company_id', 'job_id', 'side']);
        });
        DB::statement("alter table enquiry_briefs add constraint enquiry_briefs_side_check check (side in ('customer', 'company'))");
        DB::statement('alter table enquiry_briefs alter column side drop default');
    }

    public function down(): void
    {
        DB::statement('delete from enquiry_briefs where side = \'company\' and exists (select 1 from enquiry_briefs c where c.company_id = enquiry_briefs.company_id and c.job_id = enquiry_briefs.job_id and c.side = \'customer\')');
        Schema::table('enquiry_briefs', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'job_id', 'side']);
            $table->dropColumn('side');
            $table->unique(['company_id', 'job_id']);
        });
    }
};
