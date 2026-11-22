<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Den vystavení ve snímku (#48, review #1394): místní den okamžiku vystavení v časovém pásmu firmy, zapečetěný
 * s ostatním snímkem. Doklad ho pak nepočítá z živého pásma firmy, takže pozdější změna pásma den vystavení
 * na dokladu, v PDF ani v ISDOC nezmění.
 *
 * CHECK snímku teď počítá i s dnem vystavení. Je `NOT VALID`: doklad vystavený před tímto sloupcem ho nemá
 * a databáze jeho změnu nedovolí. Před pilotem žádné vystavené doklady nejsou; nové i měněné řádky CHECK hlídá.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->date('issue_date')->nullable();
        });
        DB::statement('alter table documents drop constraint documents_snapshot_check');
        DB::statement(<<<'SQL'
            alter table documents add constraint documents_snapshot_check check (
                num_nulls(taxable_date, issue_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash)
                    = case when state = 'draft' then 8 else 0 end
                and (prev_seal_hash is null) = (seal_no is null or seal_no = 1)
            ) not valid
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_snapshot_check');
        DB::statement(<<<'SQL'
            alter table documents add constraint documents_snapshot_check check (
                num_nulls(taxable_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash)
                    = case when state = 'draft' then 7 else 0 end
                and (prev_seal_hash is null) = (seal_no is null or seal_no = 1)
            )
            SQL);
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('issue_date');
        });
    }
};
