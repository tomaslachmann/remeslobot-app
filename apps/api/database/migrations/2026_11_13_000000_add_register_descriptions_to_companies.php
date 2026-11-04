<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Údaje z registru se doplní až po potvrzení, existující firmy zůstanou beze změny. */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('legal_form', 3)->nullable();
            $table->text('legal_form_name')->nullable();
            $table->jsonb('economic_activities')->nullable();
        });
        DB::statement("ALTER TABLE companies ADD CONSTRAINT companies_legal_form_check CHECK (legal_form IS NULL OR legal_form ~ '^[0-9]{3}$')");
        DB::statement("ALTER TABLE companies ADD CONSTRAINT companies_economic_activities_array_check CHECK (economic_activities IS NULL OR jsonb_typeof(economic_activities) = 'array')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE companies DROP CONSTRAINT companies_economic_activities_array_check');
        DB::statement('ALTER TABLE companies DROP CONSTRAINT companies_legal_form_check');
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['legal_form', 'legal_form_name', 'economic_activities']);
        });
    }
};
