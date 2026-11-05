<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            CompanyTable::foreign($table, 'assigned_room_id', 'rooms')->nullable();
        });
        DB::statement('alter table rooms add constraint rooms_assignment_check check (assigned_room_id is null or assigned_room_id <> id)');
        Schema::table('room_messages', function (Blueprint $table) {
            CompanyTable::foreign($table, 'origin_room_id', 'rooms')->nullable();
            $table->boolean('excluded_from_turn')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'origin_room_id']);
            $table->dropColumn(['origin_room_id', 'excluded_from_turn']);
        });
        DB::statement('alter table rooms drop constraint rooms_assignment_check');
        Schema::table('rooms', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'assigned_room_id']);
            $table->dropColumn('assigned_room_id');
        });
    }
};
