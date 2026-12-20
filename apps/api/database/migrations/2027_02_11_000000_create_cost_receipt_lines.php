<?php

use App\Domain\Costs\Actions\RecordReceiptLines;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Položky účtenky pod nákladem (#1463, CONTEXT: Účtenka, Náklad): kandidátní řádky pro přeúčtování, jak je přečetl
 * model. Jsou podklad, ne řádky dokladu: nemění náklad ani jeho součet. Patří k nákladu a k fotce, ze které jsou
 * přečtené; když se fotka od nákladu odpojí, položky jiné fotky k nákladu už nepatří. `id` je stabilní identifikátor
 * položky, na který se odkáže řádek konceptu (#1464). Co model nepřečetl, je prázdné a v `unclear_fields`. Sleva z účtenky
 * je položka se zápornou částkou (rozhodnutí zakladatele 20. 12. 2026), takže součet položek sedí se zaplacenou částkou.
 *
 * Zapisuje se jen akcí {@see RecordReceiptLines} v `Actions::run` (RLS); náklad i fotka jsou složené cizí klíče na tutéž firmu.
 *
 * Fotku s položkami nejde smazat (`restrict`) ani po odpojení od nákladu: položky na ni ukazují dál.
 * TODO(#73): výmaz fotky s položkami má skončit doménovým odmítnutím jako u `costs.file_id`, ne chybou cizího klíče.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_receipt_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'cost_id', 'costs', index: false);
            CompanyTable::foreign($table, 'file_id', 'files');
            $table->unsignedSmallInteger('position');
            $table->string('name', 500)->nullable();
            $table->decimal('quantity', 12, 3)->nullable();
            $table->string('unit', 32)->nullable();
            $table->bigInteger('unit_price')->nullable();
            $table->bigInteger('total')->nullable();
            $table->jsonb('unclear_fields')->default('[]');
            $table->timestampTz('created_at');
            // Jedna fotka u jednoho nákladu se čte jednou: opakované čtení položky nezdvojí.
            $table->unique(['company_id', 'cost_id', 'file_id', 'position']);
        });
        DB::statement(<<<'SQL'
            alter table cost_receipt_lines
                add constraint cost_receipt_lines_position_check check (position >= 1),
                add constraint cost_receipt_lines_quantity_check check (quantity > 0),
                add constraint cost_receipt_lines_unit_check check (unit in ('metre', 'square_metre', 'cubic_metre', 'piece', 'package', 'hour', 'day', 'kilogram', 'tonne', 'litre', 'lump_sum', 'kilometre', 'set', 'roll')),
                add constraint cost_receipt_lines_amounts_check check (unit_price <> 0 and abs(unit_price) <= 9007199254740991 and total <> 0 and abs(total) <= 9007199254740991),
                add constraint cost_receipt_lines_unclear_fields_check check (jsonb_typeof(unclear_fields) = 'array')
            SQL);
        CompanyTable::enableRls('cost_receipt_lines');
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_receipt_lines');
    }
};
