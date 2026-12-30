<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Se kterými dohodami řemeslník střet vyřešil (#2470, ADR 0051): místo přednosti nade vším starším (`prevails`) nese
 * verze ID právě těch verzí, které karta jmenovala a u kterých řekl „jednej sama“. Bez cizího klíče jako `origin_ref`:
 * verze, která už není, nic neřeší. Dosavadní `prevails` svůj střet uložený nemá, takže se nepřevádí na nic a Bára se
 * při něm zeptá znovu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rule_versions', function (Blueprint $table): void {
            $table->jsonb('settles')->default('[]');
            $table->dropColumn('prevails');
        });
        DB::statement("alter table rule_versions add constraint rule_versions_settles_check check (jsonb_typeof(settles) = 'array')");
    }

    public function down(): void
    {
        Schema::table('rule_versions', function (Blueprint $table): void {
            $table->dropColumn('settles');
            $table->boolean('prevails')->default(false);
        });
    }
};
