<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Minule v rozhovoru (CONTEXT: Minule, #220): do kterého záznamu řemeslník svůj rozhovor viděl.
 * Jeden řádek na člena firmy; patří firmě (RLS, složený cizí klíč na členství) a jen jemu
 * (`CompanyTable::ownedByUser`). Posouvá se jen dopředu, akcí v `Actions::run`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversation_reads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            // `seq` posledního viděného záznamu (záznamy začínají 1, prázdný rozhovor Minule nemá).
            $table->unsignedBigInteger('seen_seq');
            // Kdy se Minule naposledy posunulo: podle dne firmy z tohoto času mluví věta o změnách.
            $table->timestampTz('seen_at', 6);
            $table->unique(['company_id', 'user_id']);
        });
        DB::statement('alter table conversation_reads add constraint conversation_reads_seen_seq_check check (seen_seq >= 1)');
        CompanyTable::enableRls('conversation_reads');
        CompanyTable::ownedByUser('conversation_reads');
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_reads');
    }
};
