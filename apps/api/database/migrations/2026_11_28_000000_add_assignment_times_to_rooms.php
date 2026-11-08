<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kdy se místnost přiřadila a kdy se z cílové místnosti přiřazení vrátilo: tah podle toho pozná, že psal nad cizími zprávami (#692).
        Schema::table('rooms', function (Blueprint $table) {
            $table->timestampTz('assigned_at', 6)->nullable();
            $table->timestampTz('assignment_returned_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['assigned_at', 'assignment_returned_at']);
        });
    }
};
