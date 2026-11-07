<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            CompanyTable::foreign($table, 'supersedes_id', 'proposals', index: false)->nullable();
            $table->unique(['company_id', 'supersedes_id']);
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropForeign(['company_id', 'supersedes_id']);
            $table->dropUnique(['company_id', 'supersedes_id']);
            $table->dropColumn('supersedes_id');
        });
    }
};
