<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kdy stráž podnět poslala do dávky (#223). Podnět, který si dávku odčekal, se už znovu neodkládá,
 * jinak by nad stropem nikdy nebyl na řadě; samotné `due_at` to neřekne, protože i „podívej se
 * znovu“ je na později.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_cues', function (Blueprint $table) {
            $table->timestampTz('batched_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_cues', function (Blueprint $table) {
            $table->dropColumn('batched_at');
        });
    }
};
