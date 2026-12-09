<?php

use App\Domain\Proposals\Actions\RequestSignature;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Žádost o podpis karty (#1810, ADR 0049 zásada 7): kdo, kdy, jeho slova a otisk obsahu, ke kterému patří
 * ({@see RequestSignature}). Bez žádosti `null`; žádost není odpověď, stav karty nemění. Před pilotem nejsou data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->jsonb('signature_request')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('signature_request');
        });
    }
};
