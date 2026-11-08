<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Skončený tah se nemění, proto vlastní připisovací záznam: vstupy tahu zase čekají na odpověď (#479).
        Schema::create('assistant_turn_reopenings', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->uuid('turn_id');
            $table->foreign(['company_id', 'turn_id'])->references(['company_id', 'id'])->on('assistant_turns')->cascadeOnDelete();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->primary(['company_id', 'turn_id']);
        });
        CompanyTable::enableLogRls('assistant_turn_reopenings');
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_turn_reopenings');
    }
};
