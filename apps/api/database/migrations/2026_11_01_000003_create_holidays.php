<?php

use App\Support\Time\CzechHolidays;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Sdílená data bez firmy, a proto bez RLS. Pro dotazy na volné časy v SQL.
        Schema::create('holidays', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->string('name');
        });

        foreach (range(2026, 2035) as $year) {
            foreach (CzechHolidays::forYear($year) as $date => $name) {
                DB::table('holidays')->insert(['date' => $date, 'name' => $name]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
