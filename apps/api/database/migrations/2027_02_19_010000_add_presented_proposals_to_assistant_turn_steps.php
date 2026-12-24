<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Čekající karty, o kterých výsledek nástroje s řemeslníkem mluví (`presented_proposal_ids`, pole ID): volání kartu
 * založilo, tatáž už čekala, týkalo se jí odmítnutí, nebo se na ně Bára zeptala. Podle nich se pozná, která karta je
 * v rozhovoru na řadě (`CardInReach`, ADR 0049). `proposal_id` kroku dál znamená jen „volání kartu založilo nebo
 * vyřídilo“. Odkazy bez cizího klíče jako ostatní odkazy kroku.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->jsonb('presented_proposal_ids')->nullable();
        });
        DB::statement("ALTER TABLE assistant_turn_steps ADD CONSTRAINT assistant_turn_steps_presented_proposals_check CHECK (presented_proposal_ids IS NULL OR (kind = 'tool_result' AND jsonb_typeof(presented_proposal_ids) = 'array'))");
    }

    public function down(): void
    {
        Schema::table('assistant_turn_steps', function (Blueprint $table) {
            $table->dropColumn('presented_proposal_ids');
        });
    }
};
