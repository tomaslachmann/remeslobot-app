<?php

use App\Support\Database\RangeColumn;
use App\Support\Tenancy\SharedTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Sazby DPH jako sdílená data (ADR 0039, #46): stejné pro všechny firmy, bez RLS, aplikace je smí
 * jen číst. Sazba se vybírá podle data plnění, proto `valid_during`; změnu sazby přidá nová
 * migrace, která starou uzavře a novou založí. Naplněné jsou aktuální sazby a snížená 15 % před
 * sloučením sazeb k 1. 1. 2024.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create extension if not exists btree_gist');

        Schema::create('vat_rates', function (Blueprint $table) {
            $table->string('code');
            $table->integer('rate_bp');
        });
        DB::statement('alter table vat_rates add column valid_during daterange not null');
        RangeColumn::addBoundedCheck('vat_rates', 'valid_during', openEnd: true);
        DB::statement('alter table vat_rates add primary key (code, valid_during)');
        DB::statement('alter table vat_rates add constraint vat_rates_rate_bp_check check (rate_bp >= 0 and rate_bp < 10000)');
        DB::statement('alter table vat_rates add constraint vat_rates_no_overlap exclude using gist (code with =, valid_during with &&)');

        DB::table('vat_rates')->insert([
            ['code' => 'standard', 'rate_bp' => 2100, 'valid_during' => '[2013-01-01,)'],
            ['code' => 'reduced', 'rate_bp' => 1500, 'valid_during' => '[2013-01-01,2024-01-01)'],
            ['code' => 'reduced', 'rate_bp' => 1200, 'valid_during' => '[2024-01-01,)'],
        ]);

        SharedTable::readOnlyForApp('vat_rates');
    }

    public function down(): void
    {
        Schema::dropIfExists('vat_rates');
    }
};
