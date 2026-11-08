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
            // Kdy vrácení převzal konzument: do té doby platí rezerva pro tah založený těsně po něm.
            $table->timestampTz('assignment_return_settled_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropColumn(['assigned_at', 'assignment_returned_at', 'assignment_return_settled_at']);
        });
    }
};
