<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Oslovení člena: tyká, nebo vyká mu parťák (#1646). Patří členovi, ne firmě; hodnoty jsou
 * `TradesmanAddress`. Výchozí je tykání, jak parťák mluvil dosud (vize v4 „tyká Frantovi“),
 * takže se pro nikoho nic nemění, dokud řemeslník neřekne jinak.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->string('address_form', 16)->default('informal');
        });
        DB::statement("alter table memberships add constraint memberships_address_form_check check (address_form in ('informal', 'formal'))");
    }

    public function down(): void
    {
        DB::statement('alter table memberships drop constraint memberships_address_form_check');
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('address_form'));
    }
};
