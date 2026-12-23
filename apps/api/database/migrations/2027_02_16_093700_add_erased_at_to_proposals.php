<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Značka návrhu, jehož obsah vyprázdnil výmaz člověka (#296 díl C, ADR 0040): obsah už neříká, co se mělo provést,
 * takže exekutor schválený návrh se značkou neprovádí a vyřídí ho jako neprovedený.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->timestampTz('erased_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('erased_at');
        });
    }
};
