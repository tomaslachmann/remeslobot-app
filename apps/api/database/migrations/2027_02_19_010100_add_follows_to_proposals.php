<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Karta, ze které tahle karta vznikla (`follows_id`): provedení schválené karty založilo další („Zrušeno. Mám mu to
 * napsat?“, „Poslat nabídku?“ po slevě, upomínka po vyřízení). Podle toho se pozná, že navazuje na věc, kterou řemeslník
 * právě vyřídil, a je v rozhovoru na řadě (`CardInReach`, ADR 0049). Odkaz bez cizího klíče jako `supersedes_id`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->uuid('follows_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('proposals', function (Blueprint $table) {
            $table->dropColumn('follows_id');
        });
    }
};
