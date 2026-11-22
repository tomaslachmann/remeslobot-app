<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Splatnost a způsob platby ve snímku (#271, rozhodnutí zakladatele 22. 11. 2026): splatnost je den vystavení plus
 * lhůta (výchozí 14 dní), způsob platby rozhodne o QR platbě. Obojí se zapečetí s ostatním snímkem.
 *
 * CHECK snímku je vyžaduje u každého vystaveného dokladu. Splatnost leží mezi dnem vystavení a dnem vystavení plus
 * 365 dní, stejně jako mez lhůty v `PaymentTerms::MAX_DUE_DAYS`. Bezhotovostní doklad nemá zaokrouhlení hotovosti
 * (`cash_rounding` ve snímku součtů je 0, stejně jako hlídá `DocumentContent`). Řádek nese všechno, proto stačí
 * CHECKy a trigger `protect_document` se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->date('due_date')->nullable();
            $table->string('payment_method', 16)->nullable();
        });
        DB::statement(<<<'SQL'
            alter table documents
                add constraint documents_payment_method_check check (payment_method in ('cash', 'cashless')),
                add constraint documents_due_date_check check (due_date between issue_date and issue_date + 365),
                add constraint documents_cashless_rounding_check check (
                    payment_method <> 'cashless' or totals->>'cash_rounding' is not distinct from '0'
                )
            SQL);
        self::snapshotCheck('taxable_date, issue_date, due_date, payment_method, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash', 10);
    }

    public function down(): void
    {
        self::snapshotCheck('taxable_date, issue_date, price_basis, supplier_snapshot, buyer_snapshot, totals, seal_no, seal_hash', 8);
        DB::statement('alter table documents drop constraint documents_payment_method_check, drop constraint documents_due_date_check, drop constraint documents_cashless_rounding_check');
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn(['due_date', 'payment_method']);
        });
    }

    /** CHECK snímku: koncept nemá žádný ze sloupců snímku `$columns`, vystavený doklad všechny. */
    private static function snapshotCheck(string $columns, int $count): void
    {
        DB::statement('alter table documents drop constraint documents_snapshot_check');
        DB::statement(<<<SQL
            alter table documents add constraint documents_snapshot_check check (
                num_nulls({$columns}) = case when state = 'draft' then {$count} else 0 end
                and (prev_seal_hash is null) = (seal_no is null or seal_no = 1)
            )
            SQL);
    }
};
